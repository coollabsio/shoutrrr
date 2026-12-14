<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\ValuesHiddenException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Sentry\Event;
use Sentry\Stacktrace;

/**
 * Sentry adds the body of the request and the arguments of every call to an
 * exception. Around webhooks those hold URLs, signing secrets and the text of
 * direct messages, so such an event goes without them.
 */
final class WebhookSentryScrubber
{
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
            return $event;
        }

        foreach ($stacktraces as $stacktrace) {
            foreach ($stacktrace->getFrames() as $frame) {
                $frame->setVars([]);
            }
        }

        return $event->setRequest(Arr::except($event->getRequest(), 'data'));
    }

    private static function passesThroughWebhooks(Stacktrace $stacktrace): bool
    {
        return Arr::some($stacktrace->getFrames(), static function ($frame): bool {
            $function = (string) $frame->getRawFunctionName();

            return Str::startsWith($function, 'App\\') && Str::contains($function, 'Webhook');
        });
    }
}
