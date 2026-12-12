<?php

namespace App\Services\Ai\Gateway\Features;

use App\Models\AiCustomer;
use App\Services\Ai\AiDataCleaner;
use App\Services\Ai\AiTask;

/**
 * Public reply to a comment left under a social media post, written in the
 * language of the comment. Accounts mentioned (@name) are never sent to Claude.
 */
class CommentReply extends GatewayFeatureBase
{
    /**
     * Single answer entry: the language is the comment's, unknown to the caller.
     */
    private const string ANSWER_KEY = 'reply';

    protected function feature(): string
    {
        return 'comment_reply';
    }

    public function rules(AiCustomer $customer): array
    {
        return [
            'comment' => ['required', 'string', 'max:3000'],
            'post_text' => ['nullable', 'string', 'max:3000'],
            ...$this->editorialRules(),
        ];
    }

    public function task(AiCustomer $customer, array $input): AiTask
    {
        return new AiTask(
            feature: $this->feature(),
            instructions: implode(' ', [
                'Rédige la réponse publique de l’entreprise à ce commentaire laissé sous une de ses publications, dans la langue du commentaire :',
                'une à trois phrases courtes, chaleureuses et précises, sans hashtag ni lien.',
                'Pour une demande de prix, de disponibilité ou de réservation, invite à écrire en message privé.',
                'Si le commentaire est hostile ou hors sujet, reste bref et courtois. Ne promets rien qui ne figure dans les faits fournis et ne nomme personne.',
                $this->editorialInstruction($input),
            ]),
            data: $this->data([
                'Texte de la publication' => $this->withoutMentions($input['post_text'] ?? null),
                'Commentaire reçu' => $this->withoutMentions($input['comment']),
                ...$this->editorialFields($input),
            ]),
            localeSchema: $this->objectSchema(['text' => ['type' => 'string']]),
            locales: [self::ANSWER_KEY => 'langue du commentaire reçu'],
        );
    }

    public function present(array $answer, array $input): array
    {
        return ['reply' => $answer[self::ANSWER_KEY]['text']];
    }

    /**
     * E-mail addresses also contain « @ »: they are left to the data cleaner.
     */
    private function withoutMentions(?string $text): string
    {
        return (string) preg_replace('/(?<![\w.+-])@[\w.]*\w/u', AiDataCleaner::NAME_PLACEHOLDER, (string) $text);
    }
}
