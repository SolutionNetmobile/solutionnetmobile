<?php

namespace Database\Factories;

use App\Models\AiConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiConnection>
 */
class AiConnectionFactory extends Factory
{
    /**
     * A connected site: valid sheet and API key.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sheet' => self::validSheet(),
            'api_key' => 'sk-ant-test-'.fake()->regexify('[a-z]{32}'),
            'tone_charter' => null,
            'allowed_facts' => null,
        ];
    }

    /**
     * A sheet in the version 1 exchange format.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function validSheet(array $overrides = []): array
    {
        return array_replace([
            'version' => 1,
            'client' => 'solution-netmobile',
            'workspace_id' => 'wrkspc_01TestWorkspace',
            'api_key_id' => 'apikey_01TestKey',
            'monthly_cap_eur' => 2.0,
            'usd_to_eur' => 0.92,
            'alert_threshold' => 0.8,
            'models' => [
                'seo' => 'claude-haiku-5-5',
                'excerpt' => 'claude-haiku-5-5',
                'alt_text' => 'claude-haiku-5-5',
            ],
            'issued_at' => '2026-12-05T10:00:00+01:00',
        ], $overrides);
    }

    public function withoutSheet(): static
    {
        return $this->state(['sheet' => null]);
    }

    public function withoutApiKey(): static
    {
        return $this->state(['api_key' => null]);
    }
}
