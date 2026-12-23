<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\PostFormat;
use App\Http\Requests\Post\Concerns\ValidatesTikTokOptions;
use App\Models\ConnectedAccount;
use Illuminate\Validation\ValidationException;

/**
 * Rejects per-account formats the account's platform doesn't offer (Reels on X,
 * say) and TikTok options that are inconsistent or sent for another platform, so
 * REST and MCP writes fail with the same field errors.
 */
final class PostFormatGuard
{
    use ValidatesTikTokOptions;

    /**
     * @param  array<int|string, array{connected_account_id: string, format?: string|null, tiktok?: array<string, mixed>}>  $targets
     *
     * @throws ValidationException
     */
    public static function ensureSupported(array $targets): void
    {
        $accounts = ConnectedAccount::query()
            ->whereKey(array_column($targets, 'connected_account_id'))
            ->get()
            ->keyBy('id');
        $errors = [];

        foreach ($targets as $index => $target) {
            $format = PostFormat::tryFrom((string) ($target['format'] ?? ''));

            if (! $format instanceof PostFormat) {
                continue;
            }

            $account = $accounts->get($target['connected_account_id']);

            if (! $account instanceof ConnectedAccount) {
                $errors["targets.{$index}.connected_account_id"] = 'No connected account with that id exists in this workspace.';

                continue;
            }

            if (! in_array($format, PostFormat::forPlatform($account->platform), true)) {
                $errors["targets.{$index}.format"] = "The {$format->value} format is not available on {$account->platform->value}.";
            }
        }

        $errors = [...$errors, ...self::tikTokOptionErrors($targets)];

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
