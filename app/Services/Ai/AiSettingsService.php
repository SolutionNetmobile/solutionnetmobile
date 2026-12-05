<?php

namespace App\Services\Ai;

use App\Enums\AiConnectionChange;
use App\Models\AiConnection;
use App\Models\AiConnectionLog;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Reads and updates the Netmobile account: the two API keys, the
 * dollar-to-euro rate and the global monthly cap. Only the super
 * administrator (the agency) may change them; every change is logged with
 * its author, never with a key.
 */
class AiSettingsService
{
    /**
     * Claude API keys start with "sk-ant-"; Admin API keys ("sk-ant-admin…") are refused.
     */
    public const string API_KEY_PATTERN = '/^sk-ant-(?!admin)[A-Za-z0-9_-]{20,}$/D';

    public function connection(): AiConnection
    {
        return AiConnection::query()->oldest('id')->first() ?? new AiConnection;
    }

    public function isValidApiKey(string $apiKey): bool
    {
        return preg_match(self::API_KEY_PATTERN, $apiKey) === 1;
    }

    /**
     * Replace the key of the Netmobile organization (agency site).
     *
     * @throws AuthorizationException
     */
    public function replaceApiKey(User $author, string $apiKey): void
    {
        $this->storeKey($author, 'api_key', $apiKey, AiConnectionChange::ApiKeyReplaced);
    }

    /**
     * Replace the key of the dedicated customers organization (gateway).
     *
     * @throws AuthorizationException
     */
    public function replaceClientsApiKey(User $author, string $apiKey): void
    {
        $this->storeKey($author, 'clients_api_key', $apiKey, AiConnectionChange::ClientsApiKeyReplaced);
    }

    /**
     * Update the rate and the global cap. Returns whether anything changed.
     *
     * @throws AuthorizationException
     */
    public function updateAccount(User $author, float $usdToEur, float $monthlyCapEur, float $alertThreshold): bool
    {
        $this->ensureAgency($author);

        if ($usdToEur < 0.1 || $usdToEur > 10 || $monthlyCapEur < 0 || $alertThreshold < 0 || $alertThreshold > 1) {
            throw new InvalidArgumentException('Réglages du compte IA hors limites.');
        }

        return DB::transaction(function () use ($author, $usdToEur, $monthlyCapEur, $alertThreshold): bool {
            $connection = $this->connection();
            $connection->fill([
                'usd_to_eur' => $usdToEur,
                'monthly_cap_eur' => $monthlyCapEur,
                'alert_threshold' => $alertThreshold,
            ]);

            if ($connection->exists && ! $connection->isDirty()) {
                return false;
            }

            $connection->save();

            AiConnectionLog::query()->create([
                'user_id' => $author->id,
                'change' => AiConnectionChange::AccountUpdated,
                'details' => [
                    'usd_to_eur' => $usdToEur,
                    'monthly_cap_eur' => $monthlyCapEur,
                    'alert_threshold' => $alertThreshold,
                ],
            ]);

            return true;
        });
    }

    public function canManageConnection(?User $user): bool
    {
        return $user !== null && $user->is_active && $user->isSuperAdmin();
    }

    /**
     * @throws AuthorizationException
     */
    public function ensureAgency(?User $author): void
    {
        if (! $this->canManageConnection($author)) {
            throw new AuthorizationException('Seule l’agence (super administrateur) peut modifier ce réglage IA.');
        }
    }

    /**
     * @throws AuthorizationException
     */
    private function storeKey(User $author, string $column, string $apiKey, AiConnectionChange $change): void
    {
        $this->ensureAgency($author);

        if (! $this->isValidApiKey($apiKey)) {
            throw new InvalidArgumentException('Clé API invalide.');
        }

        DB::transaction(function () use ($author, $column, $apiKey, $change): void {
            $connection = $this->connection();
            $connection->{$column} = $apiKey;
            $connection->save();

            AiConnectionLog::query()->create([
                'user_id' => $author->id,
                'change' => $change,
            ]);
        });
    }
}
