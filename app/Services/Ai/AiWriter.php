<?php

namespace App\Services\Ai;

use App\Models\Client;
use App\Models\Page;
use App\Models\Prestation;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * The site's AI features. Each one reads the record as saved in the database
 * (never the unsaved form), removes amounts and contact details, and returns
 * a proposal for the form; nothing is saved here.
 */
class AiWriter
{
    public function __construct(
        private readonly AiAssistant $assistant,
        private readonly AiDataCleaner $cleaner,
    ) {}

    /**
     * Balise title and meta description of a prestation or a page.
     *
     * @return array{meta_title: string, meta_description: string}
     *
     * @throws AiRequestFailed
     */
    public function seo(?User $user, Prestation|Page $record): array
    {
        $record = $record->fresh() ?? $record;

        $data = $record instanceof Prestation
            ? $this->cleaner->fields(['Nom de la prestation' => $record->title, 'Description courte' => $record->excerpt, 'Description détaillée' => $record->content])
            : $this->cleaner->fields(['Titre de la page' => $record->title, 'Contenu' => $record->content]);

        $answer = $this->assistant->run($user, new AiTask(
            feature: 'seo',
            instructions: 'Propose la balise title (60 caractères au plus, sans le nom du site) et la meta description (entre 120 et 155 caractères, une phrase engageante) de la page décrite dans les données.',
            data: $data,
            localeSchema: $this->textSchema(['meta_title', 'meta_description']),
            subject: $record,
        ));

        return $this->defaultLocale($answer);
    }

    /**
     * Short description of a prestation, from its detailed description.
     *
     * @throws AiRequestFailed
     */
    public function excerpt(?User $user, Prestation $prestation): string
    {
        $prestation = $prestation->fresh() ?? $prestation;

        $answer = $this->assistant->run($user, new AiTask(
            feature: 'excerpt',
            instructions: 'Rédige la description courte de cette prestation, affichée sur sa carte en page d’accueil : deux phrases, 250 caractères au plus.',
            data: $this->cleaner->fields(['Nom de la prestation' => $prestation->title, 'Description détaillée' => $prestation->content, 'Description courte actuelle' => $prestation->excerpt]),
            localeSchema: $this->textSchema(['excerpt']),
            subject: $prestation,
        ));

        return $this->defaultLocale($answer)['excerpt'];
    }

    /**
     * Alternative text of the saved image of a prestation or a page, or of a client's logo.
     *
     * @throws AiRequestFailed
     */
    public function altText(?User $user, Prestation|Page|Client $record): string
    {
        $record = $record->fresh() ?? $record;
        $path = $record instanceof Client ? $record->logo : $record->image;

        if (blank($path) || ! Storage::disk('public')->exists($path)) {
            throw new AiRequestFailed('Aucune image enregistrée : enregistrez d’abord l’image, puis relancez la demande.');
        }

        $image = AiImage::fromFile(Storage::disk('public')->path($path));

        if ($image === null) {
            throw new AiRequestFailed('Ce format d’image ne peut pas être décrit par l’IA (JPG, PNG ou WebP uniquement).');
        }

        $context = match (true) {
            $record instanceof Client => ['Logo de la référence client' => $record->name],
            $record instanceof Prestation => ['Illustration de la prestation' => $record->title],
            default => ['Illustration de la page' => $record->title],
        };

        $answer = $this->assistant->run($user, new AiTask(
            feature: 'alt_text',
            instructions: $record instanceof Client
                ? 'Rédige le texte alternatif de ce logo : « Logo de » suivi du nom, puis ce que le logo montre d’utile s’il y a lieu, 125 caractères au plus.'
                : 'Rédige le texte alternatif de l’image fournie pour une personne qui ne la voit pas : ce qu’elle montre d’utile dans ce contexte, 125 caractères au plus, sans commencer par « Image de ».',
            data: $this->cleaner->fields($context),
            localeSchema: $this->textSchema(['alt']),
            images: [$image],
            subject: $record,
        ));

        return $this->defaultLocale($answer)['alt'];
    }

    /**
     * @param  array<int, string>  $fields
     * @return array<string, mixed>
     */
    private function textSchema(array $fields): array
    {
        return [
            'type' => 'object',
            'properties' => array_fill_keys($fields, ['type' => 'string']),
            'required' => $fields,
            'additionalProperties' => false,
        ];
    }

    /**
     * The forms hold one language: the site's default one.
     *
     * @param  array<string, array<string, string>>  $answer
     * @return array<string, string>
     */
    private function defaultLocale(array $answer): array
    {
        return $answer[array_key_first(config('ai.locales'))];
    }
}
