<?php

namespace App\Models;

use App\Enums\AiConnectionChange;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit trail of the Netmobile account and of the AI customers: who changed
 * what, with the settings saved (never an API key nor a token).
 */
#[Fillable(['user_id', 'ai_customer_id', 'change', 'details'])]
class AiConnectionLog extends Model
{
    public const null UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'change' => AiConnectionChange::class,
            'details' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<AiCustomer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(AiCustomer::class, 'ai_customer_id');
    }
}
