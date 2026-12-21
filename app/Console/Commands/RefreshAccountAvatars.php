<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\ConnectedAccountStatus;
use App\Enums\Platform;
use App\Models\ConnectedAccount;
use App\Services\ConnectedAccounts\AvatarFetcher;
use App\Services\Publishing\TokenManager;
use App\Support\InstanceSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class RefreshAccountAvatars extends Command
{
    protected $signature = 'accounts:refresh-avatars';

    protected $description = 'Re-fetch profile pictures whose platform links expire (Threads, Instagram, LinkedIn Pages).';

    public function handle(TokenManager $tokens, AvatarFetcher $avatars): int
    {
        $enabled = array_keys(array_filter(app(InstanceSettings::class)->platformsEnabled()));
        $platforms = array_values(array_intersect(
            [Platform::Threads->value, Platform::Instagram->value, Platform::LinkedIn->value],
            $enabled,
        ));

        ConnectedAccount::query()
            ->withoutGlobalScopes()
            ->whereIn('platform', $platforms)
            ->where('status', ConnectedAccountStatus::Active->value)
            ->whereNull('disabled_at')
            ->lazyById()
            ->each(function (ConnectedAccount $account) use ($tokens, $avatars): void {
                if ($account->platform === Platform::LinkedIn && ($account->capabilities['linkedin_account_type'] ?? null) !== 'organization') {
                    return;
                }

                try {
                    $token = (string) ($tokens->fresh($account)['access_token'] ?? '');
                    $url = $token === '' ? null : $avatars->fetch($account, $token);
                } catch (Throwable $e) {
                    // Class only: HTTP exception messages can carry the request URL, and with it the token.
                    Log::info('Avatar refresh failed, keeping the current picture', ['account_id' => $account->id, 'error' => $e::class]);

                    return;
                }

                if ($url !== null && $url !== $account->avatar_url) {
                    $account->forceFill(['avatar_url' => $url])->save();
                }
            });

        return self::SUCCESS;
    }
}
