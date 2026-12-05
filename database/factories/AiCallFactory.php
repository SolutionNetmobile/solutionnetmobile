<?php

namespace Database\Factories;

use App\Enums\AiCallStatus;
use App\Models\AiCall;
use App\Models\AiCustomer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiCall>
 */
class AiCallFactory extends Factory
{
    /**
     * A settled, successful call.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ai_customer_id' => fn (): int => AiCustomer::internal()->id,
            'user_id' => null,
            'feature' => 'seo',
            'model' => 'claude-haiku-5-5',
            'status' => AiCallStatus::Succeeded,
            'input_tokens' => 1200,
            'output_tokens' => 300,
            'cost_usd' => 0.00027,
            'cost_eur' => 0.000248,
            'usd_to_eur' => 0.92,
        ];
    }

    /**
     * A call that cost the given amount in euros.
     */
    public function costing(float $euros): static
    {
        return $this->state([
            'cost_eur' => $euros,
            'cost_usd' => round($euros / 0.92, 6),
        ]);
    }

    public function forCustomer(AiCustomer $customer): static
    {
        return $this->state(['ai_customer_id' => $customer->id]);
    }

    public function pending(): static
    {
        return $this->state(['status' => AiCallStatus::Pending]);
    }
}
