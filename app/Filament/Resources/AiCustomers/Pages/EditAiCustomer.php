<?php

namespace App\Filament\Resources\AiCustomers\Pages;

use App\Filament\Resources\AiCustomers\AiCustomerResource;
use App\Models\AiCustomer;
use App\Models\User;
use App\Services\Ai\AiCustomerService;
use App\Services\Ai\AiSettingsService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/**
 * @property AiCustomer $record
 */
class EditAiCustomer extends EditRecord
{
    protected static string $resource = AiCustomerResource::class;

    /**
     * Token just issued, shown once on this page and never stored in clear.
     */
    public ?string $issuedToken = null;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('issueToken')
                ->label(fn (): string => $this->record->hasApiToken() ? 'Renouveler le jeton' : 'Émettre un jeton')
                ->icon(Heroicon::OutlinedKey)
                ->requiresConfirmation()
                ->modalDescription(fn (): string => $this->record->hasApiToken()
                    ? 'Le jeton actuel cessera immédiatement de fonctionner.'
                    : 'Le jeton ne sera affiché qu’une seule fois.')
                ->visible(fn (): bool => ! $this->record->is_internal && $this->isAgency())
                ->action(function (): void {
                    $this->issuedToken = app(AiCustomerService::class)->issueToken($this->agency(), $this->record);
                    $this->refreshFormData([]);
                }),
            Action::make('revokeToken')
                ->label('Révoquer le jeton')
                ->icon(Heroicon::OutlinedNoSymbol)
                ->color('danger')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->record->hasApiToken() && $this->isAgency())
                ->action(function (): void {
                    app(AiCustomerService::class)->revokeToken($this->agency(), $this->record);
                    $this->issuedToken = null;
                    Notification::make()->title('Jeton révoqué')->success()->send();
                }),
            Action::make('suspend')
                ->label('Suspendre')
                ->icon(Heroicon::OutlinedPauseCircle)
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription('Toutes les demandes IA de ce client seront refusées jusqu’à sa réactivation.')
                ->visible(fn (): bool => $this->record->is_active && $this->isAgency())
                ->action(function (): void {
                    app(AiCustomerService::class)->setActive($this->agency(), $this->record, false);
                    Notification::make()->title('Client IA suspendu')->success()->send();
                }),
            Action::make('reactivate')
                ->label('Réactiver')
                ->icon(Heroicon::OutlinedPlayCircle)
                ->color('success')
                ->visible(fn (): bool => ! $this->record->is_active && $this->isAgency())
                ->action(function (): void {
                    app(AiCustomerService::class)->setActive($this->agency(), $this->record, true);
                    Notification::make()->title('Client IA réactivé')->success()->send();
                }),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $record instanceof AiCustomer, 403);

        app(AiCustomerService::class)->update($user, $record, $data);

        return $record;
    }

    private function isAgency(): bool
    {
        $user = auth()->user();

        return app(AiSettingsService::class)->canManageConnection($user instanceof User ? $user : null);
    }

    private function agency(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $this->isAgency(), 403);

        return $user;
    }
}
