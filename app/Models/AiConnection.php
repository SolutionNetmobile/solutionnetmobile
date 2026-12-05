<?php

namespace App\Models;

use Database\Factories\AiConnectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The Netmobile account (single row): encrypted API keys of the Netmobile
 * organization (agency site) and of the dedicated customers organization,
 * dollar-to-euro rate and global monthly cap over every customer.
 * Read and write through App\Services\Ai\AiSettingsService.
 */
#[Fillable(['api_key', 'clients_api_key', 'usd_to_eur', 'monthly_cap_eur', 'alert_threshold'])]
#[Hidden(['api_key', 'clients_api_key'])]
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
            'api_key' => 'encrypted',
            'clients_api_key' => 'encrypted',
            'usd_to_eur' => 'decimal:4',
            'monthly_cap_eur' => 'decimal:2',
            'alert_threshold' => 'decimal:2',
        ];
    }

    public function hasApiKey(): bool
    {
        return filled($this->api_key);
    }

    public function hasClientsApiKey(): bool
    {
        return filled($this->clients_api_key);
    }

    /**
     * The key that bills this customer's calls: the Netmobile organization for
     * the agency site, the dedicated customers organization for the others.
     */
    public function apiKeyFor(AiCustomer $customer): ?string
    {
        $key = $customer->is_internal ? $this->api_key : $this->clients_api_key;

        return filled($key) ? (string) $key : null;
    }
}
