<?php

declare(strict_types=1);

namespace App\Services\Posts;

use App\Services\Publishing\PublishDispatcher;
use RuntimeException;

/**
 * Thrown when a post is asked to publish, schedule, or queue but would be
 * refused: it has no targets, is past publishing, or a target breaks its
 * platform's rules.
 */
class PostNotPublishableException extends RuntimeException
{
    /** What each post-level readiness issue tells the user. */
    private const array POST_ISSUE_MESSAGES = [
        'publishing' => 'This post is already publishing.',
        'published' => 'This post was already published.',
        'deleted' => 'This post was deleted.',
        'no_targets' => 'Select at least one account to publish.',
        'nothing_to_send' => PublishDispatcher::NOTHING_TO_SEND,
    ];

    /**
     * @param  array{publishable: bool, issues: list<string>, blocked: list<array{connected_account_id: string, handle: string|null, platform: string, issues: list<string>, message: string}>}  $readiness
     */
    public function __construct(public readonly array $readiness)
    {
        $postIssue = $readiness['issues'][0] ?? null;

        parent::__construct($postIssue !== null && isset(self::POST_ISSUE_MESSAGES[$postIssue])
            ? self::POST_ISSUE_MESSAGES[$postIssue]
            : "Some accounts can't be published yet.");
    }

    /**
     * The JSON body every surface returns for a refusal.
     *
     * @return array{message: string, issues: list<string>, blocked: list<array{connected_account_id: string, handle: string|null, platform: string, issues: list<string>, message: string}>}
     */
    public function body(): array
    {
        return [
            'message' => $this->getMessage(),
            'issues' => $this->readiness['issues'],
            'blocked' => $this->readiness['blocked'],
        ];
    }
}
