<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\ValuesHiddenException;
use App\Services\Webhooks\WebhookSender;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\Stacktrace;

/**
 * Keeps secrets out of what goes to Sentry.
 *
 * Sentry adds the arguments of every call to an exception, the incoming request
 * (its URL, query string and body), and the URL and query string of every
 * outgoing request to its breadcrumbs and spans. Meta's Graph APIs take the
 * access token, and for an exchange the app secret, in the query string; a
 * Discord webhook URL has its token in the path; a login form sends a password.
 * So all of these go through SecretRedactor: values whose names Sentry itself
 * counts as sensitive (token, secret, key, auth, session, password, ...) are
 * filtered, and webhook tokens and sensitive query values are cut out of every
 * string. A signed URL's `signature` is filtered in incoming and outgoing
 * requests alike. Around webhooks the request body and arguments hold URLs, signing
 * secrets and the text of direct messages, so such an event goes without them
 * altogether.
 */
final class SentryScrubber
{
    /**
     * Names that are secret in an incoming request though not on Sentry's list:
     * an OAuth callback's `code`, a two-factor `code` or `recovery_code`, and the
     * `signature` of a signed URL, which grants what the URL points at.
     */
    private const array REQUEST_SECRETS = ['code', 'signature'];

    /**
     * Names that are secret in an outgoing request though not on Sentry's list:
     * the signature of a presigned media URL (X-Amz-Signature, X-Goog-Signature),
     * which grants what the URL points at.
     */
    private const array OUTGOING_SECRETS = ['signature'];

    /** Classes whose calls carry the text of a comment reply or direct message. */
    private const array PRIVATE_TEXT_CLASSES = [
        'App\\Services\\Engagement\\CommentActions',
        'App\\Services\\Messaging\\MessageActions',
        'App\\Jobs\\SendReply',
    ];

    /**
     * Sentry's before_send hook (see config/sentry.php).
     */
    public static function beforeSend(Event $event): Event
    {
        $stacktraces = [];
        $hidesValues = false;

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(SecretRedactor::text($exception->getValue()));
            $stacktraces[] = $exception->getStacktrace();
            $hidesValues = $hidesValues || $exception->getType() === ValuesHiddenException::class;
        }

        $stacktraces = array_filter($stacktraces);
        $hidesEverything = $hidesValues || Arr::some($stacktraces, self::passesThroughHiddenValues(...));

        foreach ($stacktraces as $stacktrace) {
            foreach ($stacktrace->getFrames() as $frame) {
                $frame->setVars($hidesEverything ? [] : self::withoutSecrets($frame->getVars()));
            }
        }

        $request = $event->getRequest();

        if ($hidesEverything) {
            unset($request['data']);
        }

        return $event->setRequest(self::withoutRequestSecrets($request));
    }

    /**
     * Sentry's before_breadcrumb hook (see config/sentry.php): HTTP breadcrumbs
     * carry the URL and query string of a request, log breadcrumbs the context
     * of the line.
     */
    public static function beforeBreadcrumb(Breadcrumb $breadcrumb): ?Breadcrumb
    {
        $metadata = $breadcrumb->getMetadata();
        $query = $metadata['http.query'] ?? null;
        $scrubbed = SecretRedactor::data(Arr::except($metadata, 'http.query'), self::OUTGOING_SECRETS);

        if (is_string($query)) {
            $scrubbed['http.query'] = SecretRedactor::queryString($query, self::OUTGOING_SECRETS);
        }

        $message = $breadcrumb->getMessage();
        $scrubbedMessage = $message === null ? null : SecretRedactor::text($message, self::OUTGOING_SECRETS);

        if ($scrubbed === $metadata && $scrubbedMessage === $message) {
            return WebhookSender::beforeBreadcrumb($breadcrumb);
        }

        foreach (array_keys($metadata) as $name) {
            $breadcrumb = $breadcrumb->withoutMetadata((string) $name);
        }

        foreach ($scrubbed as $name => $value) {
            $breadcrumb = $breadcrumb->withMetadata((string) $name, $value);
        }

        if ($scrubbedMessage !== null) {
            $breadcrumb = $breadcrumb->withMessage($scrubbedMessage);
        }

        return WebhookSender::beforeBreadcrumb($breadcrumb);
    }

    /**
     * Sentry's before_send_transaction hook (see config/sentry.php). A transaction
     * carries the incoming request like an error does, its own path in its name
     * and trace data, and the URL of every outgoing request in a span.
     */
    public static function beforeSendTransaction(Event $transaction): Event
    {
        foreach ($transaction->getSpans() as $span) {
            foreach (['url', 'url.full', 'http.query'] as $field) {
                $value = $span->getData($field);

                if (is_string($value)) {
                    $span->setData([$field => $field === 'http.query' ? SecretRedactor::queryString($value, self::OUTGOING_SECRETS) : self::withoutUrlSecrets($value, self::OUTGOING_SECRETS)]);
                }
            }

            if ($span->getDescription() !== null) {
                $span->setDescription(self::withoutUrlSecrets($span->getDescription(), self::OUTGOING_SECRETS));
            }
        }

        if ($transaction->getTransaction() !== null) {
            $transaction->setTransaction(SecretRoutePaths::redact($transaction->getTransaction()));
        }

        $trace = $transaction->getContexts()['trace'] ?? null;

        if (is_array($trace) && is_array($trace['data'] ?? null)) {
            $trace['data'] = array_map(
                static fn (mixed $value): mixed => is_string($value) ? self::withoutUrlSecrets($value, self::REQUEST_SECRETS) : $value,
                $trace['data'],
            );
            $transaction->setContext('trace', $trace);
        }

        return $transaction->setRequest(self::withoutRequestSecrets($transaction->getRequest()));
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private static function withoutRequestSecrets(array $request): array
    {
        if (is_string($request['url'] ?? null)) {
            $request['url'] = self::withoutUrlSecrets($request['url'], self::REQUEST_SECRETS);
        }

        if (is_string($request['query_string'] ?? null)) {
            $request['query_string'] = SecretRedactor::queryString($request['query_string'], self::REQUEST_SECRETS);
        }

        if (is_array($request['headers'] ?? null)) {
            // Named like a secret (an XSRF token), or a URL that holds one: the page a
            // request came from (Referer) can be a password-reset link.
            $request['headers'] = self::withoutSecrets($request['headers'], self::REQUEST_SECRETS);
        }

        if (is_array($request['data'] ?? null)) {
            $request['data'] = SecretRedactor::data($request['data'], self::REQUEST_SECRETS);
        } elseif (is_string($request['data'] ?? null)) {
            $request['data'] = self::withoutBodySecrets($request['data']);
        }

        return $request;
    }

    /**
     * SecretRedactor::data, and the secret segments of the app's own paths cut out
     * of every string left.
     *
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $alsoSensitive
     * @return array<array-key, mixed>
     */
    private static function withoutSecrets(array $data, array $alsoSensitive = []): array
    {
        $filtered = SecretRedactor::data($data, $alsoSensitive);

        array_walk_recursive($filtered, static function (mixed &$value): void {
            if (is_string($value)) {
                $value = SecretRoutePaths::redact($value);
            }
        });

        return $filtered;
    }

    /**
     * A body Sentry could not parse: read as JSON or as a form when it is one,
     * and dropped when it is neither, since its secrets cannot be told apart.
     */
    private static function withoutBodySecrets(string $body): mixed
    {
        $json = json_decode($body, true);

        if (is_array($json)) {
            return SecretRedactor::data($json, self::REQUEST_SECRETS);
        }

        parse_str($body, $form);

        if ($form !== [] && Str::contains($body, '=') && ! Str::contains($body, ' ')) {
            return SecretRedactor::data($form, self::REQUEST_SECRETS);
        }

        return SecretRedactor::FILTERED;
    }

    /**
     * @param  list<string>  $alsoSensitive
     */
    private static function withoutUrlSecrets(string $url, array $alsoSensitive = []): string
    {
        return SecretRoutePaths::redact(SecretRedactor::text($url, $alsoSensitive));
    }

    /**
     * Whether the fault happened while handling webhooks, or sending a comment reply
     * or direct message: their arguments and the request body hold signing
     * secrets, or text people wrote in private.
     */
    private static function passesThroughHiddenValues(Stacktrace $stacktrace): bool
    {
        return Arr::some($stacktrace->getFrames(), static function ($frame): bool {
            $function = (string) $frame->getRawFunctionName();

            return Str::startsWith($function, self::PRIVATE_TEXT_CLASSES)
                || (Str::startsWith($function, 'App\\') && Str::contains($function, 'Webhook'));
        });
    }
}
