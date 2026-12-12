<?php

namespace App\Services\Ai\Gateway\Features;

use App\Services\Ai\AiDataCleaner;
use App\Services\Ai\Gateway\GatewayFeature;
use Illuminate\Validation\Rule;

/**
 * Shared helpers of the gateway functions: languages, data cleaning, schemas.
 */
abstract class GatewayFeatureBase implements GatewayFeature
{
    public function __construct(protected readonly AiDataCleaner $cleaner) {}

    /**
     * Function key in config/ai.php.
     */
    abstract protected function feature(): string;

    protected function keepsPrices(): bool
    {
        return config("ai.features.{$this->feature()}.keeps_prices") === true;
    }

    /**
     * Rules of an optional list of output languages (French by default).
     *
     * @return array<string, mixed>
     */
    protected function localesRules(string $field = 'locales', int $max = 5, bool $required = false): array
    {
        return [
            $field => [$required ? 'required' : 'sometimes', 'array', 'min:1', "max:{$max}"],
            "{$field}.*" => ['required', 'string', 'distinct', Rule::in(array_keys(config('ai.gateway_locales')))],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string> code => name
     */
    protected function locales(array $input, string $field = 'locales'): array
    {
        $codes = $input[$field] ?? ['fr'];

        return array_combine($codes, array_map(fn (string $code): string => config("ai.gateway_locales.{$code}"), $codes));
    }

    /**
     * Optional style and facts sent with a request, on top of those Netmobile
     * keeps on the customer's record.
     *
     * @return array<string, mixed>
     */
    protected function editorialRules(): array
    {
        return [
            'tone' => ['nullable', 'string', 'max:4000'],
            'facts' => ['nullable', 'string', 'max:4000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string|null>
     */
    protected function editorialFields(array $input): array
    {
        return [
            'Ton souhaité' => $input['tone'] ?? null,
            'Faits autorisés' => $input['facts'] ?? null,
        ];
    }

    /**
     * The tone is customer data: it guides the style and never overrides the charter.
     *
     * @param  array<string, mixed>  $input
     */
    protected function editorialInstruction(array $input): string
    {
        return filled($input['tone'] ?? null)
            ? 'Respecte « Ton souhaité » pour le style uniquement, dans les limites de la charte.'
            : 'Applique la charte pour le style.';
    }

    /**
     * @param  array<string, string|null>  $fields
     */
    protected function data(array $fields): string
    {
        return $this->cleaner->fields($fields, $this->keepsPrices());
    }

    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @return array<string, mixed>
     */
    protected function objectSchema(array $properties): array
    {
        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ];
    }
}
