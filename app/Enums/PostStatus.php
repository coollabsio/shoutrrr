<?php

declare(strict_types=1);

namespace App\Enums;

enum PostStatus: string
{
    case Draft = 'draft';
    case Scheduled = 'scheduled';
    case Publishing = 'publishing';
    case Published = 'published';
    case Partial = 'partial';
    case Failed = 'failed';
    case Missed = 'missed';
    case Deleted = 'deleted';

    /** Why a post that is publishing or was sent can't be scheduled, queued or unscheduled. */
    public const string SCHEDULE_REFUSAL = 'Only drafts, scheduled and missed posts can be scheduled or queued.';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Scheduled => 'Scheduled',
            self::Publishing => 'Publishing',
            self::Published => 'Published',
            self::Partial => 'Partially published',
            self::Failed => 'Failed',
            self::Missed => 'Missed',
            self::Deleted => 'Deleted',
        };
    }

    /**
     * Whether a publish may start from this status. Sending a post that is
     * publishing or published again would post twice, and a deleted one must
     * stay gone.
     */
    public function canStartPublishing(): bool
    {
        return ! in_array($this, [self::Publishing, self::Published, self::Deleted], true);
    }

    /**
     * Whether the post may be scheduled, queued or unscheduled. A post that is
     * publishing or was sent must not go back into the pipeline or become a draft.
     */
    public function canBeScheduled(): bool
    {
        return in_array($this, [self::Draft, self::Scheduled, self::Missed], true);
    }

    /**
     * Only drafts (and scheduled posts, in M3) may be edited in the composer.
     */
    public function isEditable(): bool
    {
        return $this === self::Draft || $this === self::Scheduled;
    }
}
