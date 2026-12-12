<?php

namespace App\Models;

use Database\Factories\AiCustomerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A customer of the Netmobile AI ("Client IA"): monthly cap, allowed features
 * with their model, editorial settings and API token. The agency site itself
 * is the internal customer; the others use the gateway.
 * Managed through App\Services\Ai\AiCustomerService.
 */
#[Fillable(['name', 'business_type', 'is_active', 'monthly_cap_eur', 'alert_threshold', 'features', 'tone_charter', 'allowed_facts', 'allowed_sources'])]
#[Hidden(['api_token_hash'])]
class AiCustomer extends Model
{
    /** @use HasFactory<AiCustomerFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('Un client IA ne se supprime pas : suspendez-le.');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_internal' => 'boolean',
            'is_active' => 'boolean',
            'monthly_cap_eur' => 'decimal:2',
            'alert_threshold' => 'decimal:2',
            'features' => 'array',
            'allowed_sources' => 'array',
            'api_token_issued_at' => 'immutable_datetime',
        ];
    }

    /**
     * The agency site's own customer (created by migration, always present).
     */
    public static function internal(): self
    {
        return self::query()->where('is_internal', true)->firstOrFail();
    }

    /**
     * @return HasMany<AiCall, $this>
     */
    public function calls(): HasMany
    {
        return $this->hasMany(AiCall::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeExternal(Builder $query): void
    {
        $query->where('is_internal', false);
    }

    /**
     * The features this customer may use: "site" for the internal customer,
     * "gateway" for the others.
     */
    public function scope(): string
    {
        return $this->is_internal ? 'site' : 'gateway';
    }

    /**
     * Model allowed for a feature, or null when the feature is not granted,
     * not meant for this customer or its model is no longer priced.
     */
    public function modelFor(string $feature): ?string
    {
        $model = $this->features[$feature] ?? null;

        if (! is_string($model)
            || config("ai.features.{$feature}.scope") !== $this->scope()
            || ! is_array(config("ai.prices.{$model}"))) {
            return null;
        }

        return $model;
    }

    /**
     * Labels of the business types offered (config ai.business_types).
     *
     * @return array<string, string> key => label
     */
    public static function businessTypes(): array
    {
        return array_map(fn (array $type): string => $type['label'], config('ai.business_types'));
    }

    /**
     * The settings of this customer's business type; a type removed from the
     * configuration leaves a neutral one (no rule, generic texts and platforms).
     *
     * @return array{label: string, activity: string|null, rules: list<string>, site_text_kinds: array<string, string>, review_platforms: list<string>, recommended_features: array<string, string>}
     */
    public function businessType(): array
    {
        return array_replace([
            'label' => (string) $this->business_type,
            'activity' => null,
            'rules' => [],
            'site_text_kinds' => ['page' => 'une page du site', 'other' => 'un contenu du site'],
            'review_platforms' => ['google', 'other'],
            'recommended_features' => [],
        ], config("ai.business_types.{$this->business_type}") ?? []);
    }

    public function hasApiToken(): bool
    {
        return $this->api_token_hash !== null;
    }
}
