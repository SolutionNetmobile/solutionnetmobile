<?php

namespace App\Services\Ai;

/**
 * Tokens billed for one call, as reported by the API.
 */
final readonly class TokenUsage
{
    public function __construct(
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $cacheReadTokens = 0,
        public int $cacheWriteTokens = 0,
    ) {}
}
