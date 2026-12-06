<?php

namespace App\Services\Ai\Gateway;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * An error answered by the gateway API: a stable code, a French message for
 * the end user, and the HTTP status derived from the code.
 */
class GatewayError extends RuntimeException
{
    /**
     * HTTP status of every error code of the contract (docs/API-PASSERELLE-IA.md).
     *
     * @var array<string, int>
     */
    public const array STATUSES = [
        'idempotency_key_required' => 400,
        'unauthenticated' => 401,
        'budget_exceeded' => 402,
        'suspended' => 403,
        'source_not_allowed' => 403,
        'feature_not_granted' => 403,
        'unknown_feature' => 404,
        'request_in_progress' => 409,
        'invalid_request' => 422,
        'idempotency_key_reused' => 422,
        'input_too_long' => 422,
        'refused' => 422,
        'rate_limited' => 429,
        'too_many_requests' => 429,
        'service_busy' => 429,
        'incomplete' => 502,
        'unreadable' => 502,
        'not_connected' => 503,
        'global_cap_reached' => 503,
        'unavailable' => 503,
        'internal_error' => 500,
    ];

    /**
     * Seconds to wait before retrying, for the temporary errors.
     *
     * @var array<string, int>
     */
    public const array RETRY_AFTER = [
        'request_in_progress' => 30,
        'too_many_requests' => 30,
        'service_busy' => 30,
        'unavailable' => 60,
        'internal_error' => 180,
    ];

    /**
     * @param  array<string, list<string>>  $details  validation errors per field
     */
    final public function __construct(string $message, public readonly string $errorCode, public readonly array $details = [])
    {
        parent::__construct($message);
    }

    /**
     * An unexpected failure: the idempotency key stays claimed (the request may
     * have been billed) until it is stale, hence the delay before a retry.
     */
    public static function internal(): self
    {
        return new self('Erreur inattendue du service IA. Réessayez plus tard avec la même clé.', 'internal_error');
    }

    public function status(): int
    {
        return self::STATUSES[$this->errorCode] ?? 500;
    }

    /**
     * @return array<string, mixed>
     */
    public function body(): array
    {
        return ['error' => array_filter([
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'details' => $this->details,
        ], fn (mixed $value): bool => $value !== [])];
    }

    public function toResponse(?int $retryAfter = null): JsonResponse
    {
        $retryAfter ??= self::RETRY_AFTER[$this->errorCode] ?? null;

        return response()->json($this->body(), $this->status(), $retryAfter !== null ? ['Retry-After' => (string) $retryAfter] : []);
    }
}
