<?php

namespace App\Services\Ai;

/**
 * A call refused before reaching the API because too many calls are already
 * in progress (for the customer or overall): each one holds a PHP worker for
 * up to two minutes. Temporary, unlike the budget refusals.
 */
class AiConcurrencyLimitReached extends AiBudgetExceeded
{
    public static function forCustomer(): self
    {
        return new self('Trop de demandes IA sont déjà en cours pour ce compte. Réessayez dans un instant.', 'too_many_requests');
    }

    public static function overall(): self
    {
        return new self('Le service IA est très sollicité. Réessayez dans un instant.', 'service_busy');
    }
}
