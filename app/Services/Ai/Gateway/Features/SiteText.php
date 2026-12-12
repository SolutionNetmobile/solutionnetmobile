<?php

namespace App\Services\Ai\Gateway\Features;

use App\Models\AiCustomer;
use App\Services\Ai\AiTask;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;

/**
 * Text of a website element (dish, destination, product, page…), written or
 * rewritten from the customer's notes. The elements offered depend on the
 * customer's business type. Prices are removed. With "fields", a whole record
 * (title, summary, formatted text, SEO…) is written in one request.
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
            'name' => ['required_with:fields', 'nullable', 'string', 'max:150'],
            'notes' => ['required_without_all:current_text,fields', 'nullable', 'string', 'max:4000'],
            'current_text' => ['nullable', 'string', 'max:10000'],
            'length' => ['sometimes', 'string', 'in:'.implode(',', array_keys(self::LENGTHS))],
            ...$this->fieldsRules(textRequired: false),
            ...$this->editorialRules(),
            ...$this->localesRules(),
            'locales' => ['sometimes', 'array', 'min:1', Rule::when(fn (Fluent $input): bool => filled($input->get('fields')), 'max:1', 'max:5')],
        ];
    }

    public function task(AiCustomer $customer, array $input): AiTask
    {
        if (filled($input['fields'] ?? null)) {
            return $this->recordTask($customer, $input);
        }

        $length = self::LENGTHS[$input['length'] ?? 'medium'];
        $rewrite = filled($input['current_text'] ?? null);

        return new AiTask(
            feature: $this->feature(),
            instructions: implode(' ', [
                'Rédige le texte de '.$customer->businessType()['site_text_kinds'][$input['kind']].' pour le site internet du client,',
                $rewrite ? 'en améliorant le texte actuel fourni, sans en perdre les informations exactes.' : 'à partir des éléments fournis.',
                "Longueur du texte : {$length}. Propose aussi un titre court (70 caractères au plus).",
                'Texte brut, sans balise HTML ni Markdown.',
                $this->editorialInstruction($input),
            ]),
            data: $this->data([
                'Nom' => $input['name'] ?? null,
                'Éléments fournis' => $input['notes'] ?? null,
                'Texte actuel' => $input['current_text'] ?? null,
                ...$this->editorialFields($input),
            ]),
            localeSchema: $this->objectSchema(['title' => ['type' => 'string'], 'text' => ['type' => 'string']]),
            locales: $this->locales($input),
        );
    }

    public function present(array $answer, array $input): array
    {
        return filled($input['fields'] ?? null)
            ? ['fields' => $this->presentFields($answer, $input['fields'])]
            : ['texts' => $answer];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function recordTask(AiCustomer $customer, array $input): AiTask
    {
        return new AiTask(
            feature: $this->feature(),
            instructions: implode(' ', [
                'Rédige les champs demandés de la fiche de '.$customer->businessType()['site_text_kinds'][$input['kind']].' pour le site internet du client.',
                'Un champ déjà rempli est à améliorer sans en perdre les informations exactes ; un champ « (vide) » est à écrire à partir des éléments fournis.',
                'Les champs se complètent : ne répète pas les mêmes phrases de l’un à l’autre. S’il y a peu d’éléments, écris court plutôt que d’inventer ou de rester général.',
                $this->fieldsInstruction(),
                $this->editorialInstruction($input),
            ]),
            data: $this->data([
                'Nom' => $input['name'],
                'Éléments fournis' => $input['notes'] ?? null,
                ...$this->editorialFields($input),
            ])."\n\n".$this->fieldsData($input['fields']),
            localeSchema: $this->fieldsSchema($input['fields']),
            locales: $this->locales($input),
        );
    }
}
