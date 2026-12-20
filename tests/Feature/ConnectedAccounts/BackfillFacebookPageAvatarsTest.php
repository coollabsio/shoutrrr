<?php

declare(strict_types=1);

use App\Enums\Platform;
use App\Models\ConnectedAccount;

test('fills in the picture of Facebook Pages connected without one', function () {
    $page = ConnectedAccount::factory()->create(['platform' => Platform::Facebook, 'remote_account_id' => 'PAGE1', 'avatar_url' => null]);
    $other = ConnectedAccount::factory()->create(['platform' => Platform::LinkedIn, 'avatar_url' => null]);

    (require database_path('migrations/2026_12_12_000002_backfill_facebook_page_avatars.php'))->up();

    expect($page->fresh()->avatar_url)->toBe('https://graph.facebook.com/PAGE1/picture?type=large')
        ->and($other->fresh()->avatar_url)->toBeNull();
});
