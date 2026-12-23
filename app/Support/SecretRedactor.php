<?php

declare(strict_types=1);

namespace App\Support;

use Sentry\DataCollection\KeyValueCollectionBehavior;
use Sentry\DataCollection\KeyValueDataFilter;

/**
 * Takes the secrets out of URLs and text before they are logged, stored or sent
 * to Sentry: the token of a Discord webhook URL, which is a segment of its
 * path, and every query value whose name Sentry counts as sensitive (token,
 * secret, key, auth, session, password, ...). Discord keeps the webhook id, so a
 * failure can still be traced to its account.
 */
final class SecretRedactor
{
    public const string FILTERED = KeyValueDataFilter::FILTERED_VALUE;

    /** `/api/webhooks/{id}/{token}`, with or without an API version. */
    private const string WEBHOOK_TOKEN = '~(/api(?:/v\d+)?/webhooks/\d+/)[^/?#\s"\'<>\\\\]+~i';

    /** One `name=value` pair of a query string inside a URL. */
    private const string QUERY_PAIR = '~([?&])([^=&?#\s"\'<>]+)=([^&#\s"\'<>]*)~';

    /**
     * Redact every webhook token and sensitive query value in a text: a URL, an
     * error message, a log line.
     *
     * @param  list<string>  $alsoSensitive  more names to filter, beyond Sentry's list
     */
    public static function text(string $text, array $alsoSensitive = []): string
    {
        $text = (string) preg_replace(self::WEBHOOK_TOKEN, '$1'.self::FILTERED, $text);

        return (string) preg_replace_callback(
            self::QUERY_PAIR,
            static fn (array $pair): string => $pair[1].self::queryString("{$pair[2]}={$pair[3]}", $alsoSensitive),
            $text,
        );
    }

    /**
     * Redact the sensitive values of a bare query string (no leading `?`).
     *
     * @param  list<string>  $alsoSensitive
     */
    public static function queryString(string $query, array $alsoSensitive = []): string
    {
        return (string) self::filter($alsoSensitive)->filterQueryString($query);
    }

    /**
     * Filter the values of sensitive keys, at any depth, and redact every string
     * that is left. Values that are not scalars or arrays are filtered as well.
     *
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $alsoSensitive
     * @return array<array-key, mixed>
     */
    public static function data(array $data, array $alsoSensitive = []): array
    {
        $filtered = self::filter($alsoSensitive)->filterKeyValueData($data) ?? [];

        array_walk_recursive($filtered, static function (mixed &$value) use ($alsoSensitive): void {
            if (is_string($value)) {
                $value = self::text($value, $alsoSensitive);
            }
        });

        return $filtered;
    }

    /**
     * @param  list<string>  $alsoSensitive
     */
    private static function filter(array $alsoSensitive): KeyValueDataFilter
    {
        return new KeyValueDataFilter(KeyValueCollectionBehavior::denyList($alsoSensitive));
    }
}
