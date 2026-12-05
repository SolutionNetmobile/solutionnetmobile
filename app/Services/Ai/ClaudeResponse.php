<?php

namespace App\Services\Ai;

/**
 * What Claude answered, reduced to what the site needs.
 */
final readonly class ClaudeResponse
{
    /**
     * @param  int  $interruptedAttempts  earlier attempts cut off in transit (possibly billed)
     */
    public function __construct(
        public ?string $stopReason,
        public string $text,
        public TokenUsage $usage,
        public ?string $refusalCategory = null,
        public int $interruptedAttempts = 0,
    ) {}
}
