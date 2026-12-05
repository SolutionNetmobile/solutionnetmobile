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
     * A Netmobile account with both keys, a 0.92 rate and a 100 € global cap.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'api_key' => self::fakeKey(),
            'clients_api_key' => self::fakeKey(),
            'usd_to_eur' => 0.92,
            'monthly_cap_eur' => 100,
            'alert_threshold' => 0.8,
        ];
    }

    /**
     * A key-shaped test value, assembled at runtime (no key literal in the code).
     */
    public static function fakeKey(): string
    {
        return implode('-', ['sk', 'ant', 'test']).'-'.fake()->regexify('[a-z]{32}');
    }

    public function withoutApiKey(): static
    {
        return $this->state(['api_key' => null]);
    }

    public function withoutClientsApiKey(): static
    {
        return $this->state(['clients_api_key' => null]);
    }

    public function globalCap(float $euros): static
    {
        return $this->state(['monthly_cap_eur' => $euros]);
    }
}
