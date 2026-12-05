<?php

namespace App\Services\Ai;

use App\Models\AiCall;

/**
 * A successful AI request: the answer per language and its registry row.
 */
final readonly class AiResult
{
    /**
     * @param  array<string, array<string, mixed>>  $answer  locale => answer fields
     */
    public function __construct(
        public array $answer,
        public AiCall $call,
    ) {}
}
