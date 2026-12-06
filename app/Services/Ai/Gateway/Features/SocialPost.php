<?php

namespace App\Services\Ai\Gateway\Features;

use App\Models\AiCustomer;
use App\Services\Ai\AiTask;

/**
 * Social media posts. Prices are kept as given; contact details are removed.
 */
class SocialPost extends GatewayFeatureBase
{
    public const array PLATFORMS = [
        'facebook' => 'Facebook : 500 caractères au plus, ton convivial, 0 à 2 émojis',
        'instagram' => 'Instagram : 600 caractères au plus, accroche dès la première ligne, quelques émojis possibles',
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
            'details' => ['nullable', 'string', 'max:5000'],
            'variants' => ['sometimes', 'integer', 'min:1', 'max:3'],
            'hashtags' => ['sometimes', 'boolean'],
            ...$this->localesRules(max: 3),
        ];
    }

    public function task(AiCustomer $customer, array $input): AiTask
    {
        $variants = (int) ($input['variants'] ?? 1);
        $hashtags = ($input['hashtags'] ?? true) && $input['platform'] !== 'google_business';

        return new AiTask(
            feature: $this->feature(),
            instructions: implode(' ', [
                "Rédige {$variants} proposition(s) de publication différentes pour ".self::PLATFORMS[$input['platform']].'.',
                'Sujet et détails dans les données ; n’annonce rien qui n’y figure pas (date, horaire, offre, prix).',
                $hashtags ? 'Termine chaque publication par 3 à 5 hashtags pertinents.' : 'Aucun hashtag.',
                'Ne reproduis pas les marqueurs entre crochets des données retirées.',
            ]),
            data: $this->data([
                'Sujet' => $input['subject'],
                'Détails' => $input['details'] ?? null,
            ]),
            localeSchema: $this->objectSchema(['posts' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1]]),
            locales: $this->locales($input),
        );
    }

    public function present(array $answer, array $input): array
    {
        $variants = (int) ($input['variants'] ?? 1);

        return ['posts' => array_map(fn (array $fields): array => array_slice($fields['posts'], 0, $variants), $answer)];
    }
}
