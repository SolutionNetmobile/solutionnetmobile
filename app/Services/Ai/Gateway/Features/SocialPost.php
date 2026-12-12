<?php

namespace App\Services\Ai\Gateway\Features;

use App\Models\AiCustomer;
use App\Services\Ai\AiTask;

/**
 * Social media posts. Prices are kept as given unless the request excludes them;
 * contact details are removed.
 */
class SocialPost extends GatewayFeatureBase
{
    public const array PLATFORMS = [
        'facebook' => 'Facebook : 500 caractères au plus, ton convivial, 0 à 2 émojis',
        'instagram' => 'Instagram : 600 caractères au plus, accroche dès la première ligne (125 caractères au plus), quelques émojis possibles',
        'linkedin' => 'LinkedIn : 900 caractères au plus, ton professionnel, sans émoji',
        'google_business' => 'Google Business Profile : 750 caractères au plus, informatif, sans émoji',
    ];

    protected function feature(): string
    {
        return 'social_post';
    }

    public function rules(AiCustomer $customer): array
    {
        return [
            'platform' => ['required', 'string', 'in:'.implode(',', array_keys(self::PLATFORMS))],
            'subject' => ['required', 'string', 'max:2000'],
            'details' => ['nullable', 'string', 'max:8000'],
            'variants' => ['sometimes', 'integer', 'min:1', 'max:3'],
            'hashtags' => ['sometimes', 'boolean'],
            'prices' => ['sometimes', 'boolean'],
            'call_to_action' => ['nullable', 'string', 'max:200'],
            ...$this->editorialRules(),
            ...$this->localesRules(max: 3),
        ];
    }

    public function task(AiCustomer $customer, array $input): AiTask
    {
        $variants = (int) ($input['variants'] ?? 1);
        $hashtags = ($input['hashtags'] ?? true) && $input['platform'] !== 'google_business';

        return new AiTask(
            feature: $this->feature(),
            instructions: implode(' ', array_filter([
                "Rédige {$variants} proposition(s) de publication différentes pour ".self::PLATFORMS[$input['platform']].'.',
                'Sujet et détails dans les données ; n’annonce rien qui n’y figure pas (date, horaire, offre, prix).',
                $hashtags ? 'Termine chaque publication par 3 à 5 hashtags pertinents.' : 'Aucun hashtag.',
                filled($input['call_to_action'] ?? null) ? 'Termine le texte par l’appel à l’action fourni, et aucun autre, traduit si besoin.' : null,
                $this->includesPrices($input) ? null : 'Ne mentionne aucun prix.',
                $this->editorialInstruction($input),
                'Ne reproduis pas les marqueurs entre crochets des données retirées.',
            ])),
            data: $this->cleaner->fields([
                'Sujet' => $input['subject'],
                'Détails' => $input['details'] ?? null,
                'Appel à l’action' => $input['call_to_action'] ?? null,
                ...$this->editorialFields($input),
            ], $this->includesPrices($input)),
            localeSchema: $this->objectSchema(['posts' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1]]),
            locales: $this->locales($input),
        );
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function includesPrices(array $input): bool
    {
        return $this->keepsPrices() && ($input['prices'] ?? true);
    }

    public function present(array $answer, array $input): array
    {
        $variants = (int) ($input['variants'] ?? 1);

        return ['posts' => array_map(fn (array $fields): array => array_slice($fields['posts'], 0, $variants), $answer)];
    }
}
