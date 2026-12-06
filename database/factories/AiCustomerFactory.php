<?php

namespace Database\Factories;

use App\Models\AiCustomer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiCustomer>
 */
class AiCustomerFactory extends Factory
{
    /**
     * An active gateway restaurant with every gateway feature on Haiku and a 2 € cap.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'business_type' => 'restaurant',
            'is_active' => true,
            'monthly_cap_eur' => 2,
            'alert_threshold' => 0.8,
            'features' => self::allFeatures('gateway'),
            'tone_charter' => null,
            'allowed_facts' => null,
        ];
    }

    public function suspended(): static
    {
        return $this->state(['is_active' => false]);
    }

    public function businessType(string $type): static
    {
        return $this->state(['business_type' => $type]);
    }

    public function cap(float $euros): static
    {
        return $this->state(['monthly_cap_eur' => $euros]);
    }

    /**
     * Configure the internal customer (always present) for the site features.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function readyInternal(array $overrides = []): AiCustomer
    {
        $internal = AiCustomer::internal();
        $internal->forceFill(array_replace([
            'is_active' => true,
            'monthly_cap_eur' => 2,
            'alert_threshold' => 0.8,
            'features' => self::allFeatures('site'),
        ], $overrides))->save();

        return $internal;
    }

    /**
     * @return array<string, string> every feature of a scope, on Haiku
     */
    public static function allFeatures(string $scope): array
    {
        return collect(config('ai.features'))
            ->filter(fn (array $feature): bool => $feature['scope'] === $scope)
            ->map(fn (): string => 'claude-haiku-5-5')
            ->all();
    }
}
