<?php

namespace App\Services\Ai\Gateway\Features;

use App\Models\AiCustomer;
use App\Services\Ai\AiTask;

/**
 * Analysis of one page for search engines (SEO) and for generative answer
 * engines (GEO), from the content sent by the application (nothing is
 * fetched from the web). Prices are removed.
 */
class SeoGeoAnalysis extends GatewayFeatureBase
{
    protected function feature(): string
    {
        return 'seo_geo_analysis';
    }

    public function rules(AiCustomer $customer): array
    {
        return [
            'url' => ['nullable', 'string', 'max:500'],
            'title' => ['nullable', 'string', 'max:300'],
            'meta_description' => ['nullable', 'string', 'max:500'],
            'headings' => ['nullable', 'array', 'max:60'],
            'headings.*' => ['string', 'max:300'],
            'content' => ['required', 'string', 'max:40000'],
            'business' => ['nullable', 'array:name,activity,city'],
            'business.*' => ['nullable', 'string', 'max:150'],
            'target_queries' => ['nullable', 'array', 'max:10'],
            'target_queries.*' => ['string', 'max:150'],
            ...$this->localesRules(max: 1),
        ];
    }

    public function task(AiCustomer $customer, array $input): AiTask
    {
        $business = $input['business'] ?? [];

        return new AiTask(
            feature: $this->feature(),
            instructions: implode(' ', [
                'Analyse cette page pour le référencement naturel (SEO) et pour sa reprise par les moteurs de réponse génératifs (GEO) :',
                'pertinence pour les recherches visées, balise title, meta description, structure des titres, clarté des informations',
                'pratiques (activité, lieu, horaires, offre), faits précis et vérifiables, questions auxquelles la page répond.',
                'Ne juge que ce qui figure dans les données ; ne suppose rien sur le reste du site.',
                'Donne une note de 0 à 100 pour chaque axe, les points forts, puis 3 à 10 recommandations concrètes classées par priorité.',
                'Propose aussi une balise title (60 caractères au plus) et une meta description (120 à 155 caractères).',
            ]),
            data: $this->data([
                'Adresse de la page' => $input['url'] ?? null,
                'Entreprise' => $business['name'] ?? null,
                'Activité' => $business['activity'] ?? null,
                'Ville' => $business['city'] ?? null,
                'Recherches visées' => isset($input['target_queries']) ? implode("\n", $input['target_queries']) : null,
                'Balise title actuelle' => $input['title'] ?? null,
                'Meta description actuelle' => $input['meta_description'] ?? null,
                'Titres de la page' => isset($input['headings']) ? implode("\n", $input['headings']) : null,
                'Contenu de la page' => $input['content'],
            ]),
            localeSchema: $this->objectSchema([
                'summary' => ['type' => 'string'],
                'seo_score' => ['type' => 'integer'],
                'geo_score' => ['type' => 'integer'],
                'strengths' => ['type' => 'array', 'items' => ['type' => 'string']],
                'recommendations' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'items' => $this->objectSchema([
                        'priority' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                        'area' => ['type' => 'string', 'enum' => ['seo', 'geo']],
                        'title' => ['type' => 'string'],
                        'detail' => ['type' => 'string'],
                    ]),
                ],
                'suggested_title' => ['type' => 'string'],
                'suggested_meta_description' => ['type' => 'string'],
            ]),
            locales: $this->locales($input),
        );
    }

    public function present(array $answer, array $input): array
    {
        $report = $answer[array_key_first($answer)];
        $report['seo_score'] = max(0, min(100, $report['seo_score']));
        $report['geo_score'] = max(0, min(100, $report['geo_score']));

        return ['analysis' => $report];
    }
}
