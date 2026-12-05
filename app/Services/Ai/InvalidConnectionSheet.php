<?php

namespace App\Services\Ai;

use InvalidArgumentException;

/**
 * A connection sheet refused as a whole; the message names the faulty field in French.
 */
class InvalidConnectionSheet extends InvalidArgumentException
{
    public static function because(string $message): self
    {
        return new self($message);
    }
}
