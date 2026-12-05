<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * A call refused before reaching the API because it could exceed the monthly cap.
 * The message is meant for the back-office user (French).
 */
class AiBudgetExceeded extends RuntimeException
{
    public static function notConnected(): self
    {
        return new self('L’IA n’est pas raccordée : aucune demande n’est possible.');
    }

    public static function forAmounts(float $remainingEur, float $maximumEur): self
    {
        return new self(sprintf(
            'Budget IA du mois insuffisant : il reste %s € et cette demande peut coûter jusqu’à %s €.',
            number_format(max(0, $remainingEur), 2, ',', "\u{202F}"),
            number_format($maximumEur, 2, ',', "\u{202F}"),
        ));
    }
}
