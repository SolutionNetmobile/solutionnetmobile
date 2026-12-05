<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * A call refused before reaching the API: no key, customer suspended,
 * feature not granted, or a cap (customer or global) that could be exceeded.
 * The message is meant for the end user (French).
 */
class AiBudgetExceeded extends RuntimeException
{
    public static function notConnected(): self
    {
        return new self('L’IA n’est pas raccordée : aucune demande n’est possible.');
    }

    public static function suspended(): self
    {
        return new self('L’accès à l’IA est suspendu pour ce compte. Contactez Netmobile.');
    }

    public static function featureNotGranted(): self
    {
        return new self('Cette fonction IA n’est pas incluse dans votre formule.');
    }

    public static function forAmounts(float $remainingEur, float $maximumEur): self
    {
        return new self(sprintf(
            'Budget IA du mois insuffisant : il reste %s € et cette demande peut coûter jusqu’à %s €.',
            self::euros(max(0, $remainingEur)),
            self::euros($maximumEur),
        ));
    }

    public static function globalCapReached(): self
    {
        return new self('Le service IA a atteint sa limite mensuelle. Réessayez le mois prochain ou contactez Netmobile.');
    }

    private static function euros(float $amount): string
    {
        return number_format($amount, 2, ',', "\u{202F}");
    }
}
