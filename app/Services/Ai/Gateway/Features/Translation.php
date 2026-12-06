<?php

namespace App\Services\Ai\Gateway\Features;

use App\Models\AiCustomer;
use App\Services\Ai\AiTask;

/**
 * Faithful translation into one to three languages. Prices are kept;
 * e-mails and phones are removed (their markers are kept in place).
 */
class Translation extends GatewayFeatureBase
{
    protected function feature(): string
    {
        return 'translation';
    }

    public function rules(AiCustomer $customer): array
    {
        return [
            'text' => ['required', 'string', 'max:5000'],
            'source_locale' => ['nullable', 'string', 'in:'.implode(',', array_keys(config('ai.gateway_locales')))],
            'context' => ['nullable', 'string', 'max:300'],
            ...$this->localesRules('target_locales', max: 3, required: true),
        ];
    }

    public function task(AiCustomer $customer, array $input): AiTask
    {
        $source = isset($input['source_locale']) ? config("ai.gateway_locales.{$input['source_locale']}") : null;

        return new AiTask(
            feature: $this->feature(),
            instructions: implode(' ', [
                'Traduis fidèlement le texte fourni'.($source !== null ? " (rédigé en {$source})" : '').' dans chaque langue demandée.',
                'Ne résume pas, n’ajoute rien, garde la mise en forme (paragraphes, listes, retours à la ligne), les noms propres et les prix tels quels.',
                'La charte s’applique à la qualité de la langue, pas pour réécrire le contenu.',
                'Garde à l’identique les marqueurs entre crochets des données retirées, comme [téléphone retiré].',
            ]),
            data: $this->data([
                'Contexte' => $input['context'] ?? null,
                'Texte à traduire' => $input['text'],
            ]),
            localeSchema: $this->objectSchema(['text' => ['type' => 'string']]),
            locales: $this->locales($input, 'target_locales'),
        );
    }

    public function present(array $answer, array $input): array
    {
        return ['translations' => array_map(fn (array $fields): string => $fields['text'], $answer)];
    }
}
