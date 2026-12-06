<?php

namespace App\Services\Ai\Gateway;

use App\Models\AiCustomer;
use App\Services\Ai\AiTask;

/**
 * One AI function of the gateway API (declared in config/ai.php, "handler").
 * It validates the request, builds the task sent to Claude, and shapes the
 * answer returned to the customer's application.
 */
interface GatewayFeature
{
    /**
     * Validation rules of the JSON body; some allowed values depend on the
     * customer's business type.
     *
     * @return array<string, mixed>
     */
    public function rules(AiCustomer $customer): array;

    /**
     * @param  array<string, mixed>  $input  validated body
     */
    public function task(AiCustomer $customer, array $input): AiTask;

    /**
     * @param  array<string, array<string, mixed>>  $answer  locale => answer fields
     * @param  array<string, mixed>  $input  validated body
     * @return array<string, mixed> the "data" of the API response
     */
    public function present(array $answer, array $input): array;
}
