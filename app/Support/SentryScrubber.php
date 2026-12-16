<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\ValuesHiddenException;
use App\Services\Webhooks\WebhookSender;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Sentry\Breadcrumb;
use Sentry\DataCollection\KeyValueCollectionBehavior;
use Sentry\DataCollection\KeyValueDataFilter;
use Sentry\Event;
use Sentry\Stacktrace;

/**
 * Keeps secrets out of what goes to Sentry.
 *
 * Sentry adds the arguments of every call to an exception and the query string
 * of every outgoing request to its breadcrumbs and spans. Meta's Graph APIs take
 * the access token, and for an exchange the app secret, in the query string, so
 * call arguments and query values whose names Sentry itself counts as sensitive
 * (token, secret, key, auth, ...) are filtered everywhere. Around webhooks the
 * request body and arguments hold URLs, signing secrets and the text of direct
 * messages, so such an event goes without them altogether.
 */
final class SentryScrubber
{
    /** The breadcrumb and span fields that carry an outgoing request's query string, alone or in its URL. */
    private const array QUERY_FIELDS = ['http.query' => false, 'url.full' => true];

    /**
     * Sentry's before_send hook (see config/sentry.php).
     */
    public static function beforeSend(Event $event): Event
    {
        $stacktraces = [];
        $hidesValues = false;

        foreach ($event->getExceptions() as $exception) {
            $stacktraces[] = $exception->getStacktrace();
            $hidesValues = $hidesValues || $exception->getType() === ValuesHiddenException::class;
        }

        $stacktraces = array_filter($stacktraces);

        if (! $hidesValues && ! Arr::some($stacktraces, self::passesThroughWebhooks(...))) {
            foreach ($stacktraces as $stacktrace) {
                foreach ($stacktrace->getFrames() as $frame) {
                    $frame->setVars(self::filter()->filterKeyValueData($frame->getVars()) ?? []);
                }
            }

            return $event;
        }

        foreach ($stacktraces as $stacktrace) {
            foreach ($stacktrace->getFrames() as $frame) {
                $frame->setVars([]);
            }
        }

        return $event->setRequest(Arr::except($event->getRequest(), 'data'));
    }

    /**
     * Sentry's before_breadcrumb hook (see config/sentry.php).
     */
    public static function beforeBreadcrumb(Breadcrumb $breadcrumb): ?Breadcrumb
    {
        foreach (self::QUERY_FIELDS as $field => $isUrl) {
            $value = $breadcrumb->getMetadata()[$field] ?? null;

            if (is_string($value)) {
                $breadcrumb = $breadcrumb->withMetadata($field, self::withoutSecretQueryValues($value, $isUrl));
            }
        }

        return WebhookSender::beforeBreadcrumb($breadcrumb);
    }

    /**
     * Sentry's before_send_transaction hook (see config/sentry.php).
     */
    public static function beforeSendTransaction(Event $transaction): Event
    {
        foreach ($transaction->getSpans() as $span) {
            foreach (self::QUERY_FIELDS as $field => $isUrl) {
                $value = $span->getData($field);

                if (is_string($value)) {
                    $span->setData([$field => self::withoutSecretQueryValues($value, $isUrl)]);
                }
            }
        }

        return $transaction;
    }

    /**
     * Filter the sensitive values of a query string, or of the query of a URL.
     */
    private static function withoutSecretQueryValues(string $value, bool $isUrl): string
    {
        if (! $isUrl) {
            return (string) self::filter()->filterQueryString($value);
        }

        if (! Str::contains($value, '?')) {
            return $value;
        }

        $query = Str::after($value, '?');
        $fragment = Str::contains($query, '#') ? '#'.Str::after($query, '#') : '';

        return Str::before($value, '?').'?'.self::filter()->filterQueryString(Str::before($query, '#')).$fragment;
    }

    /** Sentry's own list of sensitive names. */
    private static function filter(): KeyValueDataFilter
    {
        return new KeyValueDataFilter(KeyValueCollectionBehavior::denyList());
    }

    private static function passesThroughWebhooks(Stacktrace $stacktrace): bool
    {
        return Arr::some($stacktrace->getFrames(), static function ($frame): bool {
            $function = (string) $frame->getRawFunctionName();

            return Str::startsWith($function, 'App\\') && Str::contains($function, 'Webhook');
        });
    }
}
