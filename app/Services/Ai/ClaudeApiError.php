<?php

namespace App\Services\Ai;

use RuntimeException;
use Throwable;

/**
 * The API could not answer. The message is technical (registry and logs only).
 */
class ClaudeApiError extends RuntimeException
{
    /**
     * @param  int  $interruptedAttempts  attempts cut off in transit (timeout, lost connection), possibly billed
     */
    public function __construct(string $message, public readonly int $interruptedAttempts = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
