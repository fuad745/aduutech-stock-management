<?php

namespace App\Filament\Resources\Employees\Pages;

use App\Enums\UserRole;
use App\Filament\Resources\Employees\EmployeeResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditEmployee extends EditRecord
{
    protected static string $resource = EmployeeResource::class;

    /**
     * `role` and `is_active` are not mass assignable on User, so they are set
     * explicitly here. An admin can never change their own role or
     * deactivate themself, whatever the submitted form state says.
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless(auth()->user()?->isAdmin() ?? false, 403);

        $privileged = [];

        if (! EmployeeResource::isOwnAccount($record)) {
            if (array_key_exists('role', $data)) {
                $role = UserRole::tryFrom((string) $data['role']);

                if ($role !== null) {
                    $privileged['role'] = $role->value;
                }
            }

            if (array_key_exists('is_active', $data)) {
                $privileged['is_active'] = (bool) $data['is_active'];
            }
        }

        unset($data['role'], $data['is_active']);

        $record->fill($data);
        $record->forceFill($privileged);
        $record->save();

        return $record;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
