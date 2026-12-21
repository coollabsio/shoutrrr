<?php

declare(strict_types=1);

namespace App\Services\ConnectedAccounts;

use App\Enums\Platform;
use App\Models\ConnectedAccount;
use App\Services\Publishing\Connectors\LinkedInConnector;
use Illuminate\Support\Facades\Http;

/**
 * Current profile picture link for platforms that only hand out signed, expiring
 * CDN links (Threads, Instagram, LinkedIn Pages). Null when the platform has none
 * or the call failed, so the caller keeps the link it already has.
 */
class AvatarFetcher
{
    public function fetch(ConnectedAccount $account, string $token): ?string
    {
        return match ($account->platform) {
            Platform::Threads => $this->threads($token),
            Platform::Instagram => $this->instagram($account, $token),
            Platform::LinkedIn => $this->linkedInPageLogo($account->remote_account_id, $token),
            default => null,
        };
    }

    private function threads(string $token): ?string
    {
        $response = Http::timeout(10)->get('https://graph.threads.net/v1.0/me', [
            'fields' => 'threads_profile_picture_url',
            'access_token' => $token,
        ]);

        return $this->url($response->json('threads_profile_picture_url'), $response->ok());
    }

    private function instagram(ConnectedAccount $account, string $token): ?string
    {
        $response = Http::timeout(10)->get(sprintf(
            'https://graph.facebook.com/%s/%s',
            config('services.facebook.graph_version'),
            $account->remote_account_id,
        ), ['fields' => 'profile_picture_url', 'access_token' => $token]);

        return $this->url($response->json('profile_picture_url'), $response->ok());
    }

    public function linkedInPageLogo(string $organizationId, string $token): ?string
    {
        $headers = [
            'LinkedIn-Version' => (string) config('services.linkedin-openid.api_version', LinkedInConnector::DEFAULT_VERSION),
            'X-Restli-Protocol-Version' => '2.0.0',
        ];

        $organization = Http::timeout(10)->withToken($token)->withHeaders($headers)
            ->get('https://api.linkedin.com/rest/organizations/'.$organizationId);
        $logo = $organization->json('logoV2.original');

        if (! $organization->ok() || ! is_string($logo)) {
            return null;
        }

        $image = Http::timeout(10)->withToken($token)->withHeaders($headers)
            ->get('https://api.linkedin.com/rest/images/'.rawurlencode('urn:li:image:'.substr($logo, strrpos($logo, ':') + 1)));

        return $this->url($image->json('downloadUrl'), $image->ok());
    }

    private function url(mixed $value, bool $ok): ?string
    {
        return $ok && is_string($value) && str_starts_with($value, 'https://') ? $value : null;
    }
}
