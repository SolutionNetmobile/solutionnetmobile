<?php

namespace App\Filament\Resources\AiCustomers\Pages;

use App\Filament\Resources\AiCustomers\AiCustomerResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListAiCustomers extends ListRecords
{
    protected static string $resource = AiCustomerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
