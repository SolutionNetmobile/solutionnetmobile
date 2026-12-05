<?php

namespace App\Models;

use App\Services\Ai\ConnectionSheet;
use App\Services\Ai\InvalidConnectionSheet;
use Database\Factories\AiConnectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The site's single connection to the Claude API: agency sheet, encrypted key
 * and the editorial settings sent with every request.
 * Read and write through App\Services\Ai\AiSettingsService.
 */
#[Fillable(['sheet', 'api_key', 'tone_charter', 'allowed_facts'])]
#[Hidden(['api_key'])]
class AiConnection extends Model
{
    /** @use HasFactory<AiConnectionFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sheet' => 'array',
            'api_key' => 'encrypted',
        ];
    }

    /**
     * The stored sheet, re-validated against the current price grid
     * (null when absent or no longer valid, which blocks every call).
     */
    public function connectionSheet(): ?ConnectionSheet
    {
        if (! is_array($this->sheet)) {
            return null;
        }

        try {
            return ConnectionSheet::fromArray(
                $this->sheet,
                config('ai.sheet_versions'),
                array_keys(config('ai.prices')),
                array_keys(config('ai.features')),
            );
        } catch (InvalidConnectionSheet) {
            return null;
        }
    }

    public function hasApiKey(): bool
    {
        return filled($this->api_key);
    }

    public function isConnected(): bool
    {
        return $this->hasApiKey() && $this->connectionSheet() !== null;
    }
}
