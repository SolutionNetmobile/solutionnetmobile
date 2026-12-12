<?php

namespace App\Services\Ai\Gateway\Features;

use App\Services\Ai\AiDataCleaner;
use App\Services\Ai\Gateway\GatewayFeature;
use Closure;
use Illuminate\Validation\Rule;

/**
 * Shared helpers of the gateway functions: languages, data cleaning, schemas.
 */
abstract class GatewayFeatureBase implements GatewayFeature
{
    private const int MAX_FIELDS = 40;

    /** A longer answer would not fit in the time allowed for one attempt. */
    private const int MAX_FIELDS_LENGTH = 8000;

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
     * Rules of the optional list of fields of one record (title, summary,
     * text…), handled together in a single request. Each key is found again in
     * the answer.
     *
     * @return array<string, mixed>
     */
    protected function fieldsRules(bool $textRequired): array
    {
        return [
            'fields' => ['sometimes', 'list', 'min:1', 'max:'.self::MAX_FIELDS, function (string $attribute, mixed $value, Closure $fail): void {
                $length = array_sum(array_map(fn (mixed $field): int => is_string($field['text'] ?? null) ? mb_strlen($field['text']) : 0, (array) $value));

                if ($length > self::MAX_FIELDS_LENGTH) {
                    $fail('Les champs dépassent '.self::MAX_FIELDS_LENGTH.' caractères au total : envoyez-les en plusieurs demandes.');
                }
            }],
            'fields.*.key' => ['required', 'string', 'distinct', 'regex:/\A[a-z][a-z0-9_]{0,39}\z/'],
            'fields.*.label' => ['required', 'string', 'max:100'],
            'fields.*.text' => [$textRequired ? 'required' : 'nullable', 'string'],
            'fields.*.format' => ['sometimes', 'string', 'in:text,html'],
            'fields.*.max' => ['nullable', 'integer', 'min:10', 'max:5000'],
        ];
    }

    /**
     * The fields as data: key, label, format, maximum length and current text.
     *
     * @param  list<array<string, mixed>>  $fields
     */
    protected function fieldsData(array $fields): string
    {
        return implode("\n\n", array_map(function (array $field): string {
            $isHtml = $this->isHtml($field);
            $text = $isHtml
                ? $this->cleaner->cleanHtml($field['text'] ?? null, $this->keepsPrices())
                : $this->cleaner->clean($field['text'] ?? null, $this->keepsPrices());
            $limits = array_filter([
                $isHtml ? 'HTML simple' : 'texte brut',
                isset($field['max']) ? "{$field['max']} caractères au plus" : null,
            ]);

            return "Champ {$field['key']} — {$this->cleaner->clean($field['label'])} (".implode(', ', $limits).") :\n".($text !== '' ? $text : '(vide)');
        }, $fields));
    }

    protected function fieldsInstruction(): string
    {
        return implode(' ', [
            'Réponds champ par champ, avec la même clé, en respectant le format et la longueur maximale indiqués pour chacun.',
            'Un champ « texte brut » ne contient ni HTML ni Markdown ; un champ « HTML simple » utilise seulement les balises p, br, strong, em, a, h2, h3, ul, ol, li et blockquote.',
            'Garde à l’identique les repères entre doubles crochets comme [[1]], y compris dans les adresses des liens : ils remplacent des coordonnées et des liens.',
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    protected function fieldsSchema(array $fields): array
    {
        return $this->objectSchema(array_fill_keys(array_column($fields, 'key'), ['type' => 'string']));
    }

    /**
     * @param  array<string, array<string, mixed>>  $answer
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, array<string, string>> locale => key => text
     */
    protected function presentFields(array $answer, array $fields): array
    {
        $htmlKeys = array_column(array_filter($fields, $this->isHtml(...)), 'key');

        return array_map(fn (array $texts): array => collect($texts)
            ->map(fn (string $text, string $key): string => in_array($key, $htmlKeys, true) ? $this->cleaner->simpleHtml($text) : $text)
            ->all(), $answer);
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function isHtml(array $field): bool
    {
        return ($field['format'] ?? 'text') === 'html';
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
