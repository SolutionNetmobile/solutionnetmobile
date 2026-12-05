<?php

namespace App\Models;

use App\Enums\AiCallStatus;
use Carbon\CarbonInterface;
use Database\Factories\AiCallFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * One Claude API call. Created "pending" with the maximum cost reserved, then
 * settled once with the real cost; never modified afterwards nor deleted.
 */
#[Fillable([
    'ai_customer_id', 'user_id', 'feature', 'model', 'status', 'input_tokens', 'output_tokens',
    'cache_read_tokens', 'cache_write_tokens', 'cost_usd', 'cost_eur', 'usd_to_eur',
    'subject_type', 'subject_id', 'error_message',
])]
class AiCall extends Model
{
    /** @use HasFactory<AiCallFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::updating(function (AiCall $call): void {
            if ($call->getOriginal('status') !== AiCallStatus::Pending || $call->status === AiCallStatus::Pending) {
                throw new LogicException('Un appel du registre IA ne peut être modifié qu’une fois, pour passer de « en cours » à son statut final.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('Le registre des appels IA ne peut pas être supprimé.');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => AiCallStatus::class,
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cache_read_tokens' => 'integer',
            'cache_write_tokens' => 'integer',
            'cost_usd' => 'decimal:6',
            'cost_eur' => 'decimal:6',
            'usd_to_eur' => 'decimal:4',
        ];
    }

    /**
     * @return BelongsTo<AiCustomer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(AiCustomer::class, 'ai_customer_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Calls made in [start, end).
     *
     * @param  Builder<self>  $query
     */
    public function scopeCreatedBetween(Builder $query, CarbonInterface $start, CarbonInterface $end): void
    {
        $query->where($query->qualifyColumn('created_at'), '>=', $start)
            ->where($query->qualifyColumn('created_at'), '<', $end);
    }
}
