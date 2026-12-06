<?php

namespace App\Services\Ai\Gateway\Features;

use App\Models\AiCustomer;
use App\Services\Ai\AiTask;
use Illuminate\Validation\Rule;

/**
 * Reply to a customer review, on one of the platforms of the customer's
 * business type. The author's name is never sent to Claude:
 * it is removed from the review text, and the reply names nobody.
 */
class ReviewReply extends GatewayFeatureBase
{
    protected function feature(): string
    {
        return 'review_reply';
    }

    public function rules(AiCustomer $customer): array
    {
        return [
            'review' => ['required', 'string', 'max:5000'],
            'rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'author_name' => ['nullable', 'string', 'max:100'],
            'platform' => ['nullable', 'string', Rule::in($customer->businessType()['review_platforms'])],
            'signature' => ['nullable', 'string', 'max:100'],
            ...$this->localesRules(max: 1),
        ];
    }

    public function task(AiCustomer $customer, array $input): AiTask
    {
        // Contact details first: the name may be part of an e-mail address.
        $review = $this->cleaner->withoutName($this->cleaner->clean($input['review'], $this->keepsPrices()), $input['author_name'] ?? null);
        $rating = isset($input['rating']) ? "{$input['rating']}/5" : null;

        return new AiTask(
            feature: $this->feature(),
            instructions: implode(' ', [
                'Rédige la réponse publique de l’entreprise à cet avis client : remercie, réponds précisément aux points soulevés,',
                'reste courtois et sans justification agressive si l’avis est négatif, propose de poursuivre l’échange en privé si un problème est signalé.',
                'N’invente aucun geste commercial ni aucune explication. Ne nomme ni n’interpelle l’auteur de l’avis ni aucune autre personne.',
                '600 caractères au plus.',
                filled($input['signature'] ?? null) ? 'Termine par la signature fournie.' : 'Sans signature.',
            ]),
            data: $this->data([
                'Plateforme' => $input['platform'] ?? null,
                'Note' => $rating,
                'Avis' => $review,
                'Signature' => $input['signature'] ?? null,
            ]),
            localeSchema: $this->objectSchema(['reply' => ['type' => 'string']]),
            locales: $this->locales($input),
        );
    }

    public function present(array $answer, array $input): array
    {
        return ['reply' => $answer[array_key_first($answer)]['reply']];
    }
}
