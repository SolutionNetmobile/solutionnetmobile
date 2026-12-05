<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Kinds of change recorded in the AI connection audit trail.
 */
enum AiConnectionChange: string implements HasLabel
{
    case SheetUpdated = 'sheet_updated';
    case SheetRemoved = 'sheet_removed';
    case ApiKeyReplaced = 'api_key_replaced';

    public function getLabel(): string
    {
        return match ($this) {
            self::SheetUpdated => 'Fiche de raccordement enregistrée',
            self::SheetRemoved => 'Fiche de raccordement retirée',
            self::ApiKeyReplaced => 'Clé API remplacée',
        };
    }
}
