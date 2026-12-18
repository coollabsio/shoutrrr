<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\IdempotencyKey;
use Illuminate\Console\Command;

class PruneIdempotencyKeys extends Command
{
    protected $signature = 'shoutrrr:prune-idempotency-keys';

    protected $description = 'Remove idempotency keys past their 24-hour replay window.';

    public function handle(): int
    {
        $deleted = IdempotencyKey::query()->where('expires_at', '<', now())->delete();

        $this->info("Pruned {$deleted} expired idempotency keys.");

        return self::SUCCESS;
    }
}
