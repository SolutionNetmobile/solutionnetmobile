<?php

namespace Tests\Support;

use App\Models\AiCustomer;
use App\Services\Ai\AiTask;
use App\Services\Ai\Gateway\GatewayFeature;

/**
 * A minimal gateway function for the API tests (the real ones come with stage 4).
 */
class FakeGatewayFeature implements GatewayFeature
{
    public function rules(AiCustomer $customer): array
    {
        return [
            'text' => ['required', 'string', 'max:5000'],
            // No cap on the number of languages here: the call point enforces it.
            'locales' => ['sometimes', 'array'],
            'locales.*' => ['string', 'in:fr,en,de,es,it,pt,nl'],
        ];
    }

    public function task(AiCustomer $customer, array $input): AiTask
    {
        return new AiTask(
            feature: 'site_text',
            instructions: 'Rédige un texte.',
            data: $input['text'],
            localeSchema: ['type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text'], 'additionalProperties' => false],
            locales: array_fill_keys($input['locales'] ?? ['fr'], 'Langue'),
        );
    }

    public function present(array $answer, array $input): array
    {
        return ['texts' => array_map(fn (array $fields): string => $fields['text'], $answer)];
    }
}
