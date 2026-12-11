<?php

declare(strict_types=1);

namespace App\Services\Posts;

use RuntimeException;

/**
 * Thrown when a post is asked to publish, schedule, or queue but would be
 * refused: it has no targets, or a target breaks its platform's rules.
 */
class PostNotPublishableException extends RuntimeException
{
    /**
     * @param  array{publishable: bool, issues: list<string>, blocked: list<array{connected_account_id: string, handle: string|null, platform: string, issues: list<string>, message: string}>}  $readiness
     */
    public function __construct(public readonly array $readiness)
    {
        parent::__construct($readiness['blocked'] === [] && in_array('no_targets', $readiness['issues'], true)
            ? 'Select at least one account to publish.'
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
