<?php

namespace App\Policies;

use App\Models\StockMovement;
use App\Models\User;

class StockMovementPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->hasAnyRole($user, ['Admin', 'Storekeeper', 'Viewer']);
    }

    public function view(User $user, StockMovement $movement): bool
    {
        return $this->hasAnyRole($user, ['Admin', 'Storekeeper', 'Viewer']);
    }

    public function create(User $user): bool
    {
        return $this->hasAnyRole($user, ['Admin', 'Storekeeper']);
    }

    public function update(User $user, StockMovement $movement): bool
    {
        return false;
    }

    public function delete(User $user, StockMovement $movement): bool
    {
        return $this->hasAnyRole($user, ['Admin']);
    }

    public function deleteAny(User $user): bool
    {
        return $this->hasAnyRole($user, ['Admin']);
    }

    private function hasAnyRole(User $user, array $roles): bool
    {
        if (! method_exists($user, 'hasRole')) {
            return true;
        }

        return $user->hasRole($roles);
    }
}
