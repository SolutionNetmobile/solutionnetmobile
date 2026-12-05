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
 * Reads and updates the site's connection to the Claude API.
 * Only the super administrator (the agency) may change the sheet or the key;
 * every such change is logged with its author, never with the key.
 */
class AiSettingsService
{
    /**
     * Claude API keys start with "sk-ant-"; Admin API keys ("sk-ant-admin…") are refused.
     */
    public const string API_KEY_PATTERN = '/^sk-ant-(?!admin)[A-Za-z0-9_-]{20,}$/';

    public function connection(): AiConnection
    {
        return AiConnection::query()->oldest('id')->first() ?? new AiConnection;
    }

    /**
     * @throws InvalidConnectionSheet
     */
    public function parseSheet(string $json): ConnectionSheet
    {
        return ConnectionSheet::fromJson(
            $json,
            config('ai.sheet_versions'),
            array_keys(config('ai.prices')),
            array_keys(config('ai.features')),
        );
    }

    public function isValidApiKey(string $apiKey): bool
    {
        return preg_match(self::API_KEY_PATTERN, $apiKey) === 1;
    }

    /**
     * Store a new sheet (or remove it when blank). Returns whether anything changed.
     *
     * @throws AuthorizationException
     * @throws InvalidConnectionSheet
     */
    public function updateSheet(User $author, ?string $json): bool
    {
        $this->ensureAgency($author);

        $sheet = blank($json) ? null : $this->parseSheet($json)->toArray();
        $connection = $this->connection();

        // JSON comparison: a stored 2.0 comes back from the database as 2.
        if (json_encode($sheet) === json_encode($connection->sheet)) {
            return false;
        }

        DB::transaction(function () use ($author, $connection, $sheet): void {
            $connection->sheet = $sheet;
            $connection->save();

            AiConnectionLog::query()->create([
                'user_id' => $author->id,
                'change' => $sheet === null ? AiConnectionChange::SheetRemoved : AiConnectionChange::SheetUpdated,
                'sheet' => $sheet,
            ]);
        });

        return true;
    }

    /**
     * @throws AuthorizationException
     */
    public function replaceApiKey(User $author, string $apiKey): void
    {
        $this->ensureAgency($author);

        if (! $this->isValidApiKey($apiKey)) {
            throw new InvalidArgumentException('Clé API invalide.');
        }

        DB::transaction(function () use ($author, $apiKey): void {
            $connection = $this->connection();
            $connection->api_key = $apiKey;
            $connection->save();

            AiConnectionLog::query()->create([
                'user_id' => $author->id,
                'change' => AiConnectionChange::ApiKeyReplaced,
            ]);
        });
    }

    public function updateEditorialSettings(?string $toneCharter, ?string $allowedFacts): void
    {
        $connection = $this->connection();
        $connection->fill([
            'tone_charter' => filled($toneCharter) ? trim($toneCharter) : null,
            'allowed_facts' => filled($allowedFacts) ? trim($allowedFacts) : null,
        ]);
        $connection->save();
    }

    public function canManageConnection(?User $user): bool
    {
        return $user !== null && $user->is_active && $user->isSuperAdmin();
    }

    /**
     * @throws AuthorizationException
     */
    private function ensureAgency(User $author): void
    {
        if (! $this->canManageConnection($author)) {
            throw new AuthorizationException('Seule l’agence peut modifier la fiche de raccordement et la clé API.');
        }
    }
}
