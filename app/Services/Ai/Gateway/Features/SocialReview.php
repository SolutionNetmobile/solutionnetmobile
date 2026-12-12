<?php

namespace App\Services\Ai\Gateway\Features;

use App\Models\AiCustomer;
use App\Services\Ai\AiTask;

/**
 * Reading of the statistics of recent social media posts: findings and ideas.
 */
class SocialReview extends GatewayFeatureBase
{
    private const int FINDINGS = 3;

    private const int IDEAS = 2;

    protected function feature(): string
    {
        return 'social_review';
    }

    public function rules(AiCustomer $customer): array
    {
        return [
            'posts' => ['required', 'array', 'list', 'min:1', 'max:60'],
            'posts.*' => ['required', 'array'],
            'posts.*.published' => ['required', 'string', 'max:30'],
            'posts.*.format' => ['required', 'string', 'max:30'],
            'posts.*.first_line' => ['nullable', 'string', 'max:200'],
            'posts.*.reach' => ['nullable', 'integer', 'min:0'],
            'posts.*.saved' => ['nullable', 'integer', 'min:0'],
            'posts.*.shares' => ['nullable', 'integer', 'min:0'],
            'posts.*.follows' => ['nullable', 'integer', 'min:0'],
            'posts.*.multiple' => ['nullable', 'numeric', 'min:0'],
            ...$this->localesRules(max: 1),
        ];
    }

    public function task(AiCustomer $customer, array $input): AiTask
    {
        return new AiTask(
            feature: $this->feature(),
            instructions: implode(' ', [
                'Lis les statistiques de ces publications pour le responsable de l’entreprise.',
                'Donne '.self::FINDINGS.' constats tirés uniquement des chiffres fournis, chacun en une phrase qui cite le chiffre utile,',
                'puis '.self::IDEAS.' pistes concrètes pour le mois suivant (sujet, format ou moment), en une phrase chacune.',
                'Les enregistrements et les partages comptent plus que la portée. Peu de publications : reste prudent. Ton direct, sans jargon marketing.',
            ]),
            data: $this->data(['Publications' => implode("\n", array_map($this->line(...), $input['posts']))]),
            localeSchema: $this->objectSchema([
                'findings' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1],
                'ideas' => ['type' => 'array', 'items' => ['type' => 'string']],
            ]),
            locales: $this->locales($input),
        );
    }

    public function present(array $answer, array $input): array
    {
        $review = $answer[array_key_first($answer)];

        return [
            'findings' => array_slice($review['findings'], 0, self::FINDINGS),
            'ideas' => array_slice($review['ideas'], 0, self::IDEAS),
        ];
    }

    /**
     * @param  array<string, mixed>  $post
     */
    private function line(array $post): string
    {
        return sprintf(
            '- %s · %s · « %s » · portée %s · enregistrements %s · partages %s · abonnements %s · %s',
            $post['published'],
            $post['format'],
            $post['first_line'] ?? '',
            $post['reach'] ?? '?',
            $post['saved'] ?? '?',
            $post['shares'] ?? '?',
            $post['follows'] ?? '?',
            isset($post['multiple']) ? '×'.str_replace('.', ',', (string) $post['multiple']).' la médiane' : 'sans comparaison avec la médiane',
        );
    }
}
