<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\PostingScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string $timezone
 */
#[Fillable([
    'workspace_id',
    'timezone',
])]
class PostingSchedule extends Model
{
    /** @use HasFactory<PostingScheduleFactory> */
    use HasFactory, HasUuids;

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return HasMany<PostingScheduleSlot, $this>
     */
    public function slots(): HasMany
    {
        return $this->hasMany(PostingScheduleSlot::class)
            ->orderBy('weekday')
            ->orderBy('hour')
            ->orderBy('minute');
    }

    /**
     * Replace the workspace's weekly slots, dropping duplicates and keeping order.
     *
     * @param  list<array{weekday: int, hour: int, minute?: int|null}>  $slots
     */
    public static function replaceSlots(string $workspaceId, array $slots): void
    {
        DB::transaction(function () use ($workspaceId, $slots): void {
            $schedule = self::query()->firstOrCreate(
                ['workspace_id' => $workspaceId],
            );

            $schedule->slots()->delete();

            $seen = [];
            $position = 0;
            $rows = [];

            foreach ($slots as $slot) {
                $minute = $slot['minute'] ?? 0;
                $key = $slot['weekday'].':'.$slot['hour'].':'.$minute;

                if (isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $rows[] = [
                    'weekday' => $slot['weekday'],
                    'hour' => $slot['hour'],
                    'minute' => $minute,
                    'position' => $position++,
                ];
            }

            if ($rows !== []) {
                $schedule->slots()->createMany($rows);
            }
        });
    }
}
