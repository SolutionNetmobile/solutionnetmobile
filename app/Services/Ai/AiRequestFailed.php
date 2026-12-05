<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * An AI request that produced no usable text. The message is shown to the
 * back-office user as is (French, without technical detail).
 */
class AiRequestFailed extends RuntimeException
{
    public static function forbidden(): self
    {
        return new self('Vous n’avez pas accès aux fonctions IA.');
    }

    public static function inputTooLong(): self
    {
        return new self('Le contenu à traiter est trop long pour l’IA. Raccourcissez-le puis relancez la demande.');
    }

    public static function unavailable(): self
    {
        return new self('Le service IA est momentanément indisponible. Réessayez dans quelques minutes.');
    }

    public static function refused(): self
    {
        return new self('Claude a refusé de traiter cette demande. Reformulez le contenu ou rédigez ce texte vous-même.');
    }

    public static function truncated(): self
    {
        return new self('La réponse de l’IA a été interrompue avant la fin. Relancez la demande.');
    }

    public static function unreadable(): self
    {
        return new self('La réponse de l’IA est illisible. Relancez la demande.');
    }
}
