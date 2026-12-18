<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * Standard Webhooks signing: `v1,` + base64 HMAC-SHA256 of "id.timestamp.body".
 */
class WebhookSigner
{
    private const string PREFIX = 'whsec_';

    public static function newSecret(): string
    {
        return self::PREFIX.base64_encode(random_bytes(32));
    }

    /**
     * One signature per secret, space-separated, so a receiver can verify against either.
     *
     * @param  list<string>  $secrets
     */
    public function sign(#[SensitiveParameter] array $secrets, string $id, int $timestamp, #[SensitiveParameter] string $body): string
    {
        $signedContent = "{$id}.{$timestamp}.{$body}";

        return implode(' ', array_map(
            fn (#[SensitiveParameter] string $secret): string => 'v1,'.base64_encode(hash_hmac('sha256', $signedContent, $this->key($secret), true)),
            $secrets,
        ));
    }

    /**
     * @throws InvalidArgumentException when the secret is not whsec_ plus base64, so a bad secret can never sign with an empty key.
     */
    private function key(#[SensitiveParameter] string $secret): string
    {
        $key = str_starts_with($secret, self::PREFIX) ? base64_decode(substr($secret, strlen(self::PREFIX)), true) : false;

        if ($key === false || $key === '') {
            throw new InvalidArgumentException('The webhook secret is malformed.');
        }

        return $key;
    }
}
