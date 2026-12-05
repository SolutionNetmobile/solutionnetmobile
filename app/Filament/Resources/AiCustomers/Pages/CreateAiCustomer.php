<?php

namespace App\Filament\Resources\AiCustomers\Pages;

use App\Filament\Resources\AiCustomers\AiCustomerResource;
use App\Models\User;
use App\Services\Ai\AiCustomerService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateAiCustomer extends CreateRecord
{
    protected static string $resource = AiCustomerResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return app(AiCustomerService::class)->create($user, $data);
    }
}
