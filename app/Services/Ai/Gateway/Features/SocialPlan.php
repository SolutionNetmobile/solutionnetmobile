<?php

namespace App\Services\Ai\Gateway\Features;

use App\Models\AiCustomer;
use App\Services\Ai\AiTask;
use Carbon\CarbonImmutable;

/**
 * Plan of the week's social media posts: dates, formats, subjects, hooks.
 */
class SocialPlan extends GatewayFeatureBase
{
    private const int MAX_POSTS = 4;

    /**
     * Optional lists describing the context, with their title for Claude.
     */
    private const array LISTS = [
        'scheduled' => 'Déjà prévu',
        'best_posts' => 'Meilleures publications récentes',
        'unused_subjects' => 'Sujets jamais publiés',
        'requested_subjects' => 'Sujets les plus demandés par les clients',
    ];

    protected function feature(): string
    {
        return 'social_plan';
    }

    public function rules(AiCustomer $customer): array
    {
        $lists = [];

        foreach (array_keys(self::LISTS) as $list) {
            $lists[$list] = ['nullable', 'array', 'list', 'max:50'];
            $lists["{$list}.*"] = ['required', 'string', 'max:300'];
        }

        return [
            'week_start' => ['required', 'date_format:Y-m-d'],
            ...$lists,
            ...$this->editorialRules(),
            ...$this->localesRules(max: 1),
        ];
    }

    public function task(AiCustomer $customer, array $input): AiTask
    {
        $start = CarbonImmutable::parse($input['week_start']);
        $lists = [];

        foreach (self::LISTS as $list => $title) {
            $lists[$title] = filled($input[$list] ?? null) ? '- '.implode("\n- ", $input[$list]) : '(rien)';
        }

        return new AiTask(
            feature: $this->feature(),
            instructions: implode(' ', [
                'Propose le plan de publication de la semaine : 3 ou '.self::MAX_POSTS.' publications réparties sur la semaine, sans doublon avec ce qui est déjà prévu.',
                'Pour chacune : date (AAAA-MM-JJ, dans la semaine), format, sujet précis, accroche de moins de 125 caractères, raison en une phrase.',
                'Appuie-toi sur ce qui a marché et sur les sujets demandés ou jamais publiés, en tenant compte de la saison.',
                $this->editorialInstruction($input),
            ]),
            data: $this->data([
                'Semaine' => 'du '.$start->format('Y-m-d').' au '.$start->addDays(6)->format('Y-m-d'),
                ...$lists,
                ...$this->editorialFields($input),
            ]),
            localeSchema: $this->objectSchema(['posts' => [
                'type' => 'array',
                'minItems' => 1,
                'items' => $this->objectSchema([
                    'date' => ['type' => 'string'],
                    'format' => ['type' => 'string', 'enum' => ['image', 'carousel', 'story']],
                    'subject' => ['type' => 'string'],
                    'hook' => ['type' => 'string'],
                    'why' => ['type' => 'string'],
                ]),
            ]]),
            locales: $this->locales($input),
        );
    }

    public function present(array $answer, array $input): array
    {
        return ['posts' => array_slice($answer[array_key_first($answer)]['posts'], 0, self::MAX_POSTS)];
    }
}
