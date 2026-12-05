<?php

namespace App\Services\Ai\Gateway;

use App\Models\AiCustomer;
use App\Models\AiGatewayRequest;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Idempotency keys of the gateway API.
 *
 * A key is claimed before any reservation. A billed outcome (answer, refusal,
 * incomplete or unreadable answer) is stored and replayed for the same key;
 * an outcome that cost nothing (budget, concurrency, unavailable) releases the
 * key so the request can be sent again. A key still being processed after the
 * longest possible request belongs to a dead process and may be taken over
 * (the new attempt is billed again).
 */
class AiIdempotency
{
    public const int RETENTION_HOURS = 24;

    /**
     * @return AiGatewayRequest a new claim, or a completed request to replay ($request->is_completed)
     *
     * @throws GatewayError
     */
    public function claim(AiCustomer $customer, string $key, string $feature, string $requestHash): AiGatewayRequest
    {
        // Insert first: the unique index settles two simultaneous first uses of a key
        // (locking a row that does not exist yet could deadlock instead).
        try {
            return AiGatewayRequest::query()->create([
                'ai_customer_id' => $customer->id,
                'idempotency_key' => $key,
                'feature' => $feature,
                'request_hash' => $requestHash,
            ]);
        } catch (UniqueConstraintViolationException) {
            // The key is known: replay, refuse or take over below.
        }

        return DB::transaction(function () use ($customer, $key, $feature, $requestHash): AiGatewayRequest {
            $existing = AiGatewayRequest::query()
                ->where('ai_customer_id', $customer->id)
                ->where('idempotency_key', $key)
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                // Released meanwhile by a request that cost nothing.
                throw new GatewayError('Cette demande est déjà en cours de traitement. Réessayez dans un instant avec la même clé.', 'request_in_progress');
            }

            if ($existing->feature !== $feature || ! hash_equals($existing->request_hash, $requestHash)) {
                throw new GatewayError('Cette clé d’idempotence a déjà servi pour une autre demande. Utilisez une nouvelle clé.', 'idempotency_key_reused');
            }

            if ($existing->is_completed) {
                return $existing;
            }

            if ($existing->updated_at?->greaterThan(now()->subSeconds((int) config('ai.concurrency.stale_after_seconds')))) {
                throw new GatewayError('Cette demande est déjà en cours de traitement. Réessayez dans un instant avec la même clé.', 'request_in_progress');
            }

            $existing->touch();

            return $existing;
        });
    }

    /**
     * Store a billed outcome, replayed for the same key.
     *
     * @param  array<string, mixed>  $body
     */
    public function complete(AiGatewayRequest $request, int $status, array $body, ?int $aiCallId = null): void
    {
        $request->forceFill([
            'is_completed' => true,
            'http_status' => $status,
            'response' => $body,
            'ai_call_id' => $aiCallId,
        ])->save();
    }

    /**
     * Nothing was billed: the key can be used again.
     */
    public function release(AiGatewayRequest $request): void
    {
        $request->delete();
    }

    /**
     * Delete the keys (and the stored responses) older than the retention period.
     */
    public function purgeExpired(): int
    {
        return AiGatewayRequest::query()
            ->where('created_at', '<', now()->subHours(self::RETENTION_HOURS))
            ->delete();
    }
}
