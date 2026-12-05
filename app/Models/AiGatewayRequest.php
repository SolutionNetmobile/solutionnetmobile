<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A gateway API request seen under an idempotency key: the hash of its
 * payload and, once billed, its encrypted response (kept one day).
 * Managed through App\Services\Ai\Gateway\AiIdempotency.
 */
#[Fillable(['ai_customer_id', 'idempotency_key', 'feature', 'request_hash', 'is_completed', 'http_status', 'response', 'ai_call_id'])]
#[Hidden(['response'])]
class AiGatewayRequest extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_completed' => 'boolean',
            'http_status' => 'integer',
            'response' => 'encrypted:array',
        ];
    }

    /**
     * @return BelongsTo<AiCustomer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(AiCustomer::class, 'ai_customer_id');
    }
}
