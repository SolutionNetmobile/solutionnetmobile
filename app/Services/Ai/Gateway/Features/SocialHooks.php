<?php

namespace App\Services\Ai\Gateway\Features;

use App\Models\AiCustomer;
use App\Services\Ai\AiTask;

/**
 * Opening lines to choose from for a social media post. Prices are removed.
 */
class SocialHooks extends GatewayFeatureBase
{
    private const int COUNT = 3;

    protected function feature(): string
    {
        return 'social_hooks';
    }

    public function rules(AiCustomer $customer): array
    {
        return [
            'subject' => ['required', 'string', 'max:2000'],
            'details' => ['nullable', 'string', 'max:8000'],
            ...$this->editorialRules(),
            ...$this->localesRules(max: 1),
        ];
    }

    public function task(AiCustomer $customer, array $input): AiTask
    {
        return new AiTask(
            feature: $this->feature(),
            instructions: implode(' ', [
                'Propose '.self::COUNT.' accroches (première ligne) pour une publication sur les réseaux sociaux, selon des angles différents.',
                'Chacune fait moins de 125 caractères, concrète et tirée des données, sans question rhétorique, sans émoji au début, sans hashtag.',
                $this->editorialInstruction($input),
            ]),
            data: $this->data([
                'Sujet' => $input['subject'],
                'Détails' => $input['details'] ?? null,
                ...$this->editorialFields($input),
            ]),
            localeSchema: $this->objectSchema(['hooks' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1]]),
            locales: $this->locales($input),
        );
    }

    public function present(array $answer, array $input): array
    {
        return ['hooks' => array_slice($answer[array_key_first($answer)]['hooks'], 0, self::COUNT)];
    }
}
