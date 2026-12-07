<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->hasAnyRole($user, ['Admin', 'Storekeeper', 'Viewer']);
    }

    public function view(User $user, User $model): bool
    {
        return $this->hasAnyRole($user, ['Admin', 'Storekeeper', 'Viewer']);
    }

    public function create(User $user): bool
    {
        return $this->hasAnyRole($user, ['Admin']);
    }

    public function update(User $user, User $model): bool
    {
        return $this->hasAnyRole($user, ['Admin']);
    }

    public function delete(User $user, User $model): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function hasAnyRole(User $user, array $roles): bool
    {
        if (! method_exists($user, 'hasRole')) {
            return true;
        }

        return $user->hasRole($roles);
    }
}
