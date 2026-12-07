<?php

namespace App\Filament\Resources\Employees\Pages;

use App\Filament\Resources\Employees\EmployeeResource;
use Filament\Resources\Pages\CreateRecord;

class CreateEmployee extends CreateRecord
{
    protected static string $resource = EmployeeResource::class;

    protected function afterCreate(): void
    {
        $record = $this->getRecord();
        if (method_exists($record, 'assignRole')) {
            $roleClass = 'Spatie\Permission\Models\Role';
            if (class_exists($roleClass)) {
                $roleClass::firstOrCreate(['name' => 'Storekeeper', 'guard_name' => 'web']);
                $record->assignRole('Storekeeper');
            }
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
