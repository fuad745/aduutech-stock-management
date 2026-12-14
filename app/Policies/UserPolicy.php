<?php

namespace App\Policies;

use App\Models\User;

/**
 * Employee accounts are admin-only. Accounts are never deleted (they own the
 * stock-movement audit trail) — deactivate them instead.
 */
class UserPolicy extends BasePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin();
    }

    public function view(User $user, mixed $record = null): bool
    {
        return $user->isAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, mixed $record = null): bool
    {
        return $user->isAdmin();
    }

    public function replicate(User $user, mixed $record = null): bool
    {
        return false;
    }

    public function reorder(User $user): bool
    {
        return false;
    }

    public function delete(User $user, mixed $record = null): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, mixed $record = null): bool
    {
        return false;
    }

    public function restoreAny(User $user): bool
    {
        return false;
    }

    public function forceDelete(User $user, mixed $record = null): bool
    {
        return false;
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }
}
