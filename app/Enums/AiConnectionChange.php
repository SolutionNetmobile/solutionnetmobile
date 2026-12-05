<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Kinds of change recorded in the AI audit trail (account and customers).
 * SheetUpdated and SheetRemoved only label entries made before the
 * connection sheet was replaced by the customers.
 */
enum AiConnectionChange: string implements HasLabel
{
    case SheetUpdated = 'sheet_updated';
    case SheetRemoved = 'sheet_removed';
    case ApiKeyReplaced = 'api_key_replaced';
    case ClientsApiKeyReplaced = 'clients_api_key_replaced';
    case AccountUpdated = 'account_updated';
    case CustomerCreated = 'customer_created';
    case CustomerUpdated = 'customer_updated';
    case CustomerSuspended = 'customer_suspended';
    case CustomerReactivated = 'customer_reactivated';
    case TokenIssued = 'token_issued';
    case TokenRevoked = 'token_revoked';

    public function getLabel(): string
    {
        return match ($this) {
            self::SheetUpdated => 'Fiche de raccordement enregistrée',
            self::SheetRemoved => 'Fiche de raccordement retirée',
            self::ApiKeyReplaced => 'Clé API Netmobile remplacée',
            self::ClientsApiKeyReplaced => 'Clé API des clients remplacée',
            self::AccountUpdated => 'Taux et plafond global modifiés',
            self::CustomerCreated => 'Client IA créé',
            self::CustomerUpdated => 'Client IA modifié',
            self::CustomerSuspended => 'Client IA suspendu',
            self::CustomerReactivated => 'Client IA réactivé',
            self::TokenIssued => 'Jeton d’API émis',
            self::TokenRevoked => 'Jeton d’API révoqué',
        };
    }
}
