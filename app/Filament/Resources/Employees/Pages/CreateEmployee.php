<?php

namespace App\Filament\Resources\Employees\Pages;

use App\Enums\UserRole;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateEmployee extends CreateRecord
{
    protected static string $resource = EmployeeResource::class;

    /**
     * `role` and `is_active` are not mass assignable on User, so they are set
     * explicitly here. This page is only reachable by admins (UserPolicy).
     */
    protected function handleRecordCreation(array $data): Model
    {
        abort_unless(auth()->user()?->isAdmin() ?? false, 403);

        $role = UserRole::tryFrom((string) ($data['role'] ?? '')) ?? UserRole::Storekeeper;
        $isActive = (bool) ($data['is_active'] ?? true);

        unset($data['role'], $data['is_active']);

        $record = new User($data);
        $record->forceFill([
            'role' => $role->value,
            'is_active' => $isActive,
        ]);
        $record->save();

        return $record;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
