<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

/**
 * Shared, fail-closed defaults for every model policy.
 *
 * Filament treats a policy method that does not exist as "allowed", so every
 * ability Filament can ask for (viewAny, view, create, update, delete,
 * deleteAny, restore, restoreAny, forceDelete, forceDeleteAny, reorder,
 * replicate) is declared here. Child policies only override what differs.
 *
 * Default matrix (inventory models):
 *   Admin        everything
 *   Storekeeper  view, create, update
 *   Viewer       view
 */
abstract class BasePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->anyRole($user);
    }

    public function view(User $user, mixed $record = null): bool
    {
        return $this->anyRole($user);
    }

    public function create(User $user): bool
    {
        return $user->canManageStock();
    }

    public function update(User $user, mixed $record = null): bool
    {
        return $user->canManageStock();
    }

    public function replicate(User $user, mixed $record = null): bool
    {
        return $user->canManageStock();
    }

    public function reorder(User $user): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, mixed $record = null): bool
    {
        return $user->isAdmin();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }

    public function restore(User $user, mixed $record = null): bool
    {
        return $user->isAdmin();
    }

    public function restoreAny(User $user): bool
    {
        return $user->isAdmin();
    }

    public function forceDelete(User $user, mixed $record = null): bool
    {
        return $user->isAdmin();
    }

    public function forceDeleteAny(User $user): bool
    {
        return $user->isAdmin();
    }

    protected function anyRole(User $user): bool
    {
        return $user->hasRole(UserRole::values());
    }
}
