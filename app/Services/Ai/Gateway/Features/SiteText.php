<?php

namespace App\Services\Ai\Gateway\Features;

use App\Models\AiCustomer;
use App\Services\Ai\AiTask;
use Illuminate\Validation\Rule;

/**
 * Text of a website element (dish, destination, product, page…), written or
 * rewritten from the customer's notes. The elements offered depend on the
 * customer's business type. Prices are removed.
 */
class SiteText extends GatewayFeatureBase
{
    public const array LENGTHS = [
        'short' => '300 caractères au plus',
        'medium' => 'entre 400 et 900 caractères',
        'long' => 'entre 1 200 et 2 500 caractères, en paragraphes séparés par une ligne vide',
    ];

    protected function feature(): string
    {
        return 'site_text';
    }

    public function rules(AiCustomer $customer): array
    {
        return [
            'kind' => ['required', 'string', Rule::in(array_keys($customer->businessType()['site_text_kinds']))],
            'name' => ['nullable', 'string', 'max:150'],
            'notes' => ['required_without:current_text', 'nullable', 'string', 'max:4000'],
            'current_text' => ['nullable', 'string', 'max:10000'],
            'length' => ['sometimes', 'string', 'in:'.implode(',', array_keys(self::LENGTHS))],
            ...$this->localesRules(),
        ];
    }

    public function task(AiCustomer $customer, array $input): AiTask
    {
        $length = self::LENGTHS[$input['length'] ?? 'medium'];
        $rewrite = filled($input['current_text'] ?? null);

        return new AiTask(
            feature: $this->feature(),
            instructions: implode(' ', [
                'Rédige le texte de '.$customer->businessType()['site_text_kinds'][$input['kind']].' pour le site internet du client,',
                $rewrite ? 'en améliorant le texte actuel fourni, sans en perdre les informations exactes.' : 'à partir des éléments fournis.',
                "Longueur du texte : {$length}. Propose aussi un titre court (70 caractères au plus).",
                'Texte brut, sans balise HTML ni Markdown.',
            ]),
            data: $this->data([
                'Nom' => $input['name'] ?? null,
                'Éléments fournis' => $input['notes'] ?? null,
                'Texte actuel' => $input['current_text'] ?? null,
            ]),
            localeSchema: $this->objectSchema(['title' => ['type' => 'string'], 'text' => ['type' => 'string']]),
            locales: $this->locales($input),
        );
    }

    public function present(array $answer, array $input): array
    {
        return ['texts' => $answer];
    }
}
