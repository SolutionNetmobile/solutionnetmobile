<?php

namespace App\Services\Ai;

use RuntimeException;
use Throwable;

/**
 * An AI request that produced no usable text. The message is shown to the
 * user as is (French, without technical detail); the code is stable and
 * drives the gateway API's HTTP status.
 */
class AiRequestFailed extends RuntimeException
{
    /**
     * Codes of failures where Claude answered, so the call was billed.
     *
     * @var list<string>
     */
    public const array BILLED_CODES = ['refused', 'incomplete', 'unreadable'];

    final public function __construct(string $message, public readonly string $errorCode = 'error', ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function forbidden(): self
    {
        return new self('Vous n’avez pas accès aux fonctions IA.', 'forbidden');
    }

    public static function inputTooLong(): self
    {
        return new self('Le contenu à traiter est trop long pour l’IA. Raccourcissez-le puis relancez la demande.', 'input_too_long');
    }

    public static function tooManyLocales(): self
    {
        return new self(sprintf('Une demande produit de 1 à %d langues.', (int) config('ai.max_locales')), 'invalid_request');
    }

    public static function unavailable(): self
    {
        return new self('Le service IA est momentanément indisponible. Réessayez dans quelques minutes.', 'unavailable');
    }

    public static function refused(): self
    {
        return new self('Claude a refusé de traiter cette demande. Reformulez le contenu ou rédigez ce texte vous-même.', 'refused');
    }

    public static function truncated(): self
    {
        return new self('La réponse de l’IA a été interrompue avant la fin. Relancez la demande.', 'incomplete');
    }

    public static function unreadable(): self
    {
        return new self('La réponse de l’IA est illisible. Relancez la demande.', 'unreadable');
    }

    public static function fromRefusalBeforeCall(AiBudgetExceeded $exception): self
    {
        return new self($exception->getMessage(), $exception->errorCode, $exception);
    }

    public function wasBilled(): bool
    {
        return in_array($this->errorCode, self::BILLED_CODES, true);
    }
}
