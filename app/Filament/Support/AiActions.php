<?php

namespace App\Filament\Support;

use App\Models\Client;
use App\Models\Page;
use App\Models\Prestation;
use App\Models\User;
use App\Services\Ai\AiAssistant;
use App\Services\Ai\AiRequestFailed;
use App\Services\Ai\AiWriter;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/**
 * "Proposer avec l’IA" buttons of the edit forms. They fill the form only:
 * the person reviews the proposal and saves it herself.
 * Shown to users allowed to use the AI once the feature is granted to the
 * internal customer and the Netmobile key is set; the
 * assistant checks the rights again on every request.
 */
final class AiActions
{
    /**
     * Balise title and meta description (prestations, pages).
     */
    public static function seo(): Action
    {
        return self::make('aiSeo', 'seo', function (Set $set, Prestation|Page $record, ?User $user): void {
            $proposal = app(AiWriter::class)->seo($user, $record);

            $set('meta_title', $proposal['meta_title']);
            $set('meta_description', $proposal['meta_description']);
        });
    }

    /**
     * Short description of a prestation.
     */
    public static function excerpt(): Action
    {
        return self::make('aiExcerpt', 'excerpt', function (Set $set, Prestation $record, ?User $user): void {
            $set('excerpt', app(AiWriter::class)->excerpt($user, $record));
        });
    }

    /**
     * Alternative text of the saved image (prestations, pages) or logo (clients).
     */
    public static function altText(string $altField): Action
    {
        return self::make('aiAltText', 'alt_text', function (Set $set, Prestation|Page|Client $record, ?User $user) use ($altField): void {
            $set($altField, app(AiWriter::class)->altText($user, $record));
        });
    }

    /**
     * @param  Closure(Set, mixed, ?User): void  $fill
     */
    private static function make(string $name, string $feature, Closure $fill): Action
    {
        return Action::make($name)
            ->label('Proposer avec l’IA')
            ->icon(Heroicon::OutlinedSparkles)
            // Outside the panel's transaction: the reservation must be committed
            // (and its lock released) before the call to Claude.
            ->databaseTransaction(false)
            ->visible(fn (?Model $record): bool => $record?->exists === true && app(AiAssistant::class)->isAvailableFor(self::user(), $feature))
            ->action(function (Set $set, Model $record) use ($fill): void {
                try {
                    $fill($set, $record, self::user());
                } catch (AiRequestFailed $exception) {
                    Notification::make()
                        ->title('Aucune proposition')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Proposition insérée')
                    ->body('Relisez-la, puis enregistrez pour la conserver.')
                    ->success()
                    ->send();
            });
    }

    private static function user(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
