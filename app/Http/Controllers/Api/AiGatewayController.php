<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiCustomer;
use App\Services\Ai\AiAssistant;
use App\Services\Ai\AiBudget;
use App\Services\Ai\AiRequestFailed;
use App\Services\Ai\Gateway\AiIdempotency;
use App\Services\Ai\Gateway\GatewayError;
use App\Services\Ai\Gateway\GatewayFeature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Gateway API of the AI customers (contract: docs/API-PASSERELLE-IA.md).
 */
class AiGatewayController extends Controller
{
    public const string IDEMPOTENCY_HEADER = 'Idempotency-Key';

    /**
     * The customer's access: status, business type (with the values its
     * functions accept), functions included, budget of the month.
     */
    public function account(Request $request, AiBudget $budget): JsonResponse
    {
        $customer = $this->customer($request);
        $spent = $budget->spentThisMonthEur($customer);
        $cap = (float) $customer->monthly_cap_eur;
        $businessType = $customer->businessType();

        return response()->json(['data' => [
            'name' => $customer->name,
            'active' => $customer->is_active,
            'business_type' => [
                'key' => $customer->business_type,
                'label' => $businessType['label'],
                'site_text_kinds' => array_keys($businessType['site_text_kinds']),
                'review_platforms' => $businessType['review_platforms'],
            ],
            'features' => collect($customer->features ?? [])
                ->keys()
                ->filter(fn (string $feature): bool => $customer->modelFor($feature) !== null && $this->handlerFor($feature) !== null)
                ->map(fn (string $feature): array => ['key' => $feature, 'label' => config("ai.features.{$feature}.label")])
                ->values()
                ->all(),
            'budget' => [
                'month' => now(config('ai.timezone'))->format('Y-m'),
                'cap_eur' => round($cap, 2),
                'spent_eur' => round($spent, 2),
                'remaining_eur' => round(max(0, $cap - $spent), 2),
            ],
        ]]);
    }

    public function run(Request $request, string $feature, AiAssistant $assistant, AiIdempotency $idempotency): JsonResponse
    {
        $customer = $this->customer($request);

        try {
            $handler = $this->handlerFor($feature)
                ?? throw new GatewayError('Cette fonction IA n’existe pas.', 'unknown_feature');
            $key = $this->idempotencyKey($request);
            $input = $this->validated($request, $customer, $handler);
            $claim = $idempotency->claim($customer, $key, $feature, hash('sha256', (string) json_encode($input)));
        } catch (GatewayError $error) {
            return $error->toResponse();
        }

        if ($claim->is_completed) {
            return response()->json($claim->response, (int) $claim->http_status, ['Idempotent-Replayed' => 'true']);
        }

        try {
            $result = $assistant->runForCustomer($customer, $handler->task($customer, $input));
        } catch (AiRequestFailed $exception) {
            $error = new GatewayError($exception->getMessage(), $exception->errorCode);

            if ($exception->wasBilled()) {
                $idempotency->complete($claim, $error->status(), $error->body());
            } else {
                $idempotency->release($claim);
            }

            return $error->toResponse();
        }

        $body = [
            'data' => $handler->present($result->answer, $input),
            'meta' => [
                'model' => $result->call->model,
                'cost_eur' => round((float) $result->call->cost_eur, 6),
            ],
        ];
        $idempotency->complete($claim, 200, $body, $result->call->id);

        return response()->json($body);
    }

    private function customer(Request $request): AiCustomer
    {
        return $request->attributes->get('ai_customer');
    }

    /**
     * The handler of a gateway function, null while it is not available.
     */
    private function handlerFor(string $feature): ?GatewayFeature
    {
        if (config("ai.features.{$feature}.scope") !== 'gateway') {
            return null;
        }

        $class = config("ai.features.{$feature}.handler");

        return is_string($class) && is_a($class, GatewayFeature::class, true) ? app($class) : null;
    }

    /**
     * @throws GatewayError
     */
    private function idempotencyKey(Request $request): string
    {
        $key = (string) $request->header(self::IDEMPOTENCY_HEADER, '');

        if (preg_match('/^[A-Za-z0-9._:-]{8,100}$/D', $key) !== 1) {
            throw new GatewayError('En-tête Idempotency-Key absent ou invalide (8 à 100 caractères : lettres, chiffres, . _ : -).', 'idempotency_key_required');
        }

        return $key;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws GatewayError
     */
    private function validated(Request $request, AiCustomer $customer, GatewayFeature $handler): array
    {
        if (! $request->isJson()) {
            throw new GatewayError('Le corps de la demande doit être du JSON (Content-Type: application/json).', 'invalid_request');
        }

        $validator = Validator::make($request->json()->all(), $handler->rules($customer));

        if ($validator->fails()) {
            throw new GatewayError('La demande est incomplète ou invalide.', 'invalid_request', $validator->errors()->toArray());
        }

        return $validator->validated();
    }
}
