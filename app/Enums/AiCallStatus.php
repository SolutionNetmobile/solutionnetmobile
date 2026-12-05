<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Status of a Claude API call in the call registry.
 */
enum AiCallStatus: string implements HasColor, HasLabel
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Refused = 'refused';
    case Failed = 'failed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Pending => 'En cours',
            self::Succeeded => 'Réussi',
            self::Refused => 'Refusé',
            self::Failed => 'Erreur',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Succeeded => 'success',
            self::Refused => 'gray',
            self::Failed => 'danger',
        };
    }
}
