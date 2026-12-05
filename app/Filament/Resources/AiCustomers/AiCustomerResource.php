<?php

namespace App\Filament\Resources\AiCustomers;

use App\Filament\Resources\AiCustomers\Pages\CreateAiCustomer;
use App\Filament\Resources\AiCustomers\Pages\EditAiCustomer;
use App\Filament\Resources\AiCustomers\Pages\ListAiCustomers;
use App\Filament\Resources\AiCustomers\Schemas\AiCustomerForm;
use App\Filament\Resources\AiCustomers\Tables\AiCustomersTable;
use App\Models\AiCustomer;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class AiCustomerResource extends Resource
{
    protected static ?string $model = AiCustomer::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Paramètres';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Clients IA';

    protected static ?string $modelLabel = 'client IA';

    protected static ?string $pluralModelLabel = 'clients IA';

    protected static ?string $slug = 'clients-ia';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return AiCustomerForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AiCustomersTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAiCustomers::route('/'),
            'create' => CreateAiCustomer::route('/create'),
            'edit' => EditAiCustomer::route('/{record}/edit'),
        ];
    }
}
