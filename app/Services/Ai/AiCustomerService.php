<?php

namespace App\Services\Ai;

use App\Enums\AiConnectionChange;
use App\Models\AiConnectionLog;
use App\Models\AiCustomer;
use App\Models\User;
use App\Services\Ai\Gateway\SourceGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Creates and updates the AI customers.
 *
 * Money, features, status and tokens are agency matters (super administrator);
 * the editorial settings (charter complement, allowed facts) may also be
 * edited by administrators. Every change is logged with its author; tokens
 * are only ever stored hashed and shown once.
 */
class AiCustomerService
{
    public const string TOKEN_PREFIX = 'nmia_';

    /**
     * Settings reserved to the agency.
     *
     * @var list<string>
     */
    private const array AGENCY_FIELDS = ['name', 'business_type', 'monthly_cap_eur', 'alert_threshold', 'features', 'allowed_sources'];

    /**
     * @var list<string>
     */
    private const array EDITORIAL_FIELDS = ['tone_charter', 'allowed_facts'];

    public function __construct(
        private readonly AiSettingsService $settings,
        private readonly ClaudeGateway $gateway,
    ) {}

    /**
     * @param  array{name: string, business_type: string, monthly_cap_eur: float|int|string, alert_threshold: float|int|string, features?: array<string, string|null>|null, allowed_sources?: list<string>|null, tone_charter?: string|null, allowed_facts?: string|null}  $attributes
     *
     * @throws AuthorizationException
     */
    public function create(User $author, array $attributes): AiCustomer
    {
        $this->settings->ensureAgency($author);

        $customer = new AiCustomer(['is_active' => true]);
        // The type is required: an absent one is checked as empty.
        $customer->fill($this->clean($customer, $attributes + ['business_type' => null], [...self::AGENCY_FIELDS, ...self::EDITORIAL_FIELDS]));

        return DB::transaction(function () use ($author, $customer): AiCustomer {
            $customer->save();
            $this->log($author, $customer, AiConnectionChange::CustomerCreated, $this->snapshot($customer));

            return $customer;
        });
    }

    /**
     * Save the fields the author may change; the others are ignored.
     * Returns whether anything changed.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws AuthorizationException
     */
    public function update(User $author, AiCustomer $customer, array $attributes): bool
    {
        $fields = $this->settings->canManageConnection($author)
            ? [...self::AGENCY_FIELDS, ...self::EDITORIAL_FIELDS]
            : self::EDITORIAL_FIELDS;

        if (! $this->canEditEditorial($author)) {
            throw new AuthorizationException('Vous ne pouvez pas modifier les clients IA.');
        }

        $customer->fill($this->clean($customer, Arr::only($attributes, $fields), $fields));

        // The same features in another order are not a change.
        if ($customer->isDirty('features') && self::sameFeatures($customer->features, $customer->getOriginal('features'))) {
            $customer->features = $customer->getOriginal('features');
        }

        if (! $customer->isDirty()) {
            return false;
        }

        $changed = array_keys($customer->getDirty());

        DB::transaction(function () use ($author, $customer, $changed): void {
            $customer->save();
            $this->log($author, $customer, AiConnectionChange::CustomerUpdated, Arr::only($this->snapshot($customer), $changed));
        });

        return true;
    }

    /**
     * Suspend (every request refused at once) or reactivate a customer.
     *
     * @throws AuthorizationException
     */
    public function setActive(User $author, AiCustomer $customer, bool $isActive): void
    {
        $this->settings->ensureAgency($author);

        if ($customer->is_active === $isActive) {
            return;
        }

        DB::transaction(function () use ($author, $customer, $isActive): void {
            $customer->forceFill(['is_active' => $isActive])->save();
            $this->log($author, $customer, $isActive ? AiConnectionChange::CustomerReactivated : AiConnectionChange::CustomerSuspended);
        });
    }

    /**
     * Issue a new API token (the previous one stops working). The plain token
     * is returned once and never stored.
     *
     * @throws AuthorizationException
     */
    public function issueToken(User $author, AiCustomer $customer): string
    {
        $this->settings->ensureAgency($author);

        if ($customer->is_internal) {
            throw new InvalidArgumentException('Le client interne n’utilise pas de jeton d’API.');
        }

        $secret = Str::random(48);
        $token = self::TOKEN_PREFIX.$secret;

        DB::transaction(function () use ($author, $customer, $token, $secret): void {
            $customer->forceFill([
                'api_token_hash' => self::hashToken($token),
                'api_token_hint' => self::TOKEN_PREFIX.substr($secret, 0, 4).'…',
                'api_token_issued_at' => now(),
            ])->save();
            $this->log($author, $customer, AiConnectionChange::TokenIssued);
        });

        return $token;
    }

    /**
     * @throws AuthorizationException
     */
    public function revokeToken(User $author, AiCustomer $customer): void
    {
        $this->settings->ensureAgency($author);

        if (! $customer->hasApiToken()) {
            return;
        }

        DB::transaction(function () use ($author, $customer): void {
            $customer->forceFill(['api_token_hash' => null, 'api_token_hint' => null, 'api_token_issued_at' => null])->save();
            $this->log($author, $customer, AiConnectionChange::TokenRevoked);
        });
    }

    /**
     * The customer's Anthropic user profile, created on first need with the
     * customers organization key. Creation is not idempotent: it happens once,
     * under a lock on the customer row, and its id is stored.
     *
     * @throws AiBudgetExceeded when the customers organization key is missing
     * @throws ClaudeApiError when the API does not answer (nothing stored, retried next time)
     */
    public function ensureUserProfile(AiCustomer $customer): string
    {
        if (filled($customer->anthropic_profile_id)) {
            return $customer->anthropic_profile_id;
        }

        $apiKey = $this->settings->connection()->apiKeyFor($customer);

        if ($customer->is_internal || $apiKey === null) {
            throw AiBudgetExceeded::notConnected();
        }

        return DB::transaction(function () use ($customer, $apiKey): string {
            $locked = AiCustomer::query()->lockForUpdate()->findOrFail($customer->id);

            if (blank($locked->anthropic_profile_id)) {
                $locked->forceFill([
                    'anthropic_profile_id' => $this->gateway->createUserProfile($apiKey, $locked->name, 'netmobile-client-'.$locked->id),
                ])->save();
            }

            $customer->anthropic_profile_id = $locked->anthropic_profile_id;

            return $locked->anthropic_profile_id;
        });
    }

    /**
     * The customer a token belongs to (null when unknown or revoked).
     */
    public function findByToken(#[\SensitiveParameter] string $token): ?AiCustomer
    {
        if (! str_starts_with($token, self::TOKEN_PREFIX)) {
            return null;
        }

        return AiCustomer::query()->external()->where('api_token_hash', self::hashToken($token))->first();
    }

    public function canEditEditorial(?User $user): bool
    {
        return $user !== null && $user->is_active && $user->can('settings.manage');
    }

    /**
     * Features and models a customer may be granted: those of its scope, with priced models.
     *
     * @return array<string, string> feature => label
     */
    public static function featuresFor(AiCustomer $customer): array
    {
        return collect(config('ai.features'))
            ->filter(fn (array $feature): bool => $feature['scope'] === $customer->scope())
            ->map(fn (array $feature): string => $feature['label'])
            ->all();
    }

    private static function hashToken(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Normalise the submitted values and check money and features.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private function clean(AiCustomer $customer, array $attributes, array $fields): array
    {
        $clean = [];

        foreach (Arr::only($attributes, $fields) as $field => $value) {
            $clean[$field] = match ($field) {
                'name' => trim((string) $value),
                'business_type' => (string) $value,
                'monthly_cap_eur' => (float) $value,
                'alert_threshold' => (float) $value,
                'features' => $this->cleanFeatures($customer, is_array($value) ? $value : []),
                'allowed_sources' => self::cleanSources(is_array($value) ? $value : []),
                default => filled($value) ? trim((string) $value) : null,
            };
        }

        if (array_key_exists('name', $clean) && ($clean['name'] === '' || mb_strlen($clean['name']) > 100)) {
            throw new InvalidArgumentException('Le nom du client IA doit contenir de 1 à 100 caractères.');
        }

        if (array_key_exists('business_type', $clean) && ! array_key_exists($clean['business_type'], AiCustomer::businessTypes())) {
            throw new InvalidArgumentException('Type de client inconnu : choisissez-en un dans la liste.');
        }

        if (array_key_exists('monthly_cap_eur', $clean) && ($clean['monthly_cap_eur'] < 0 || $clean['monthly_cap_eur'] > 100000)) {
            throw new InvalidArgumentException('Le plafond mensuel doit être compris entre 0 et 100 000 €.');
        }

        if (array_key_exists('alert_threshold', $clean) && ($clean['alert_threshold'] < 0 || $clean['alert_threshold'] > 1)) {
            throw new InvalidArgumentException('Le seuil d’alerte doit être compris entre 0 et 1.');
        }

        return $clean;
    }

    /**
     * Keep the granted features (a model chosen), refuse a foreign feature or an unpriced model.
     *
     * @param  array<string, mixed>  $features
     * @return array<string, string>
     */
    private function cleanFeatures(AiCustomer $customer, array $features): array
    {
        $allowed = self::featuresFor($customer);
        $clean = [];

        foreach ($features as $feature => $model) {
            if (blank($model)) {
                continue;
            }

            if (! array_key_exists($feature, $allowed)) {
                throw new InvalidArgumentException("Fonction IA non disponible pour ce client : {$feature}.");
            }

            if (! is_string($model) || ! is_array(config("ai.prices.{$model}"))) {
                throw new InvalidArgumentException("Modèle absent de la grille de prix : {$model}.");
            }

            $clean[$feature] = $model;
        }

        // Configuration order, whatever the order submitted.
        return array_intersect_key(array_merge($allowed, $clean), $clean);
    }

    /**
     * IP addresses, ranges and domains allowed to use the token, lower case,
     * without duplicates; null when there is none (no restriction).
     *
     * @param  array<int, mixed>  $sources
     * @return list<string>|null
     */
    private static function cleanSources(array $sources): ?array
    {
        $clean = collect($sources)
            ->map(fn (mixed $source): string => mb_strtolower(trim((string) $source)))
            ->filter(fn (string $source): bool => $source !== '')
            ->unique()
            ->values();

        foreach ($clean as $source) {
            if (! SourceGuard::isValid($source)) {
                throw new InvalidArgumentException("Adresse IP ou domaine invalide : {$source}.");
            }
        }

        if ($clean->count() > SourceGuard::MAX_SOURCES) {
            throw new InvalidArgumentException('Au plus '.SourceGuard::MAX_SOURCES.' adresses IP ou domaines autorisés.');
        }

        return $clean->isEmpty() ? null : $clean->all();
    }

    /**
     * @param  array<string, string>|null  $features
     * @param  array<string, string>|null  $original
     */
    private static function sameFeatures(?array $features, ?array $original): bool
    {
        $features ??= [];
        $original ??= [];
        ksort($features);
        ksort($original);

        return $features === $original;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(AiCustomer $customer): array
    {
        return [
            'name' => $customer->name,
            'business_type' => $customer->business_type,
            'monthly_cap_eur' => (float) $customer->monthly_cap_eur,
            'alert_threshold' => (float) $customer->alert_threshold,
            'features' => $customer->features ?? [],
            'allowed_sources' => $customer->allowed_sources ?? [],
            'tone_charter' => $customer->tone_charter,
            'allowed_facts' => $customer->allowed_facts,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $details
     */
    private function log(User $author, AiCustomer $customer, AiConnectionChange $change, ?array $details = null): void
    {
        AiConnectionLog::query()->create([
            'user_id' => $author->id,
            'ai_customer_id' => $customer->id,
            'change' => $change,
            'details' => $details,
        ]);
    }
}
