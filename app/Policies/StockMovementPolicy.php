<?php

namespace App\Policies;

use App\Models\User;

/**
 * Movements are an audit trail: anyone with a role may read them, admins and
 * storekeepers may record them, nobody may edit them, and only an admin may
 * remove one (which reverts stock through StockMovementService).
 */
class StockMovementPolicy extends BasePolicy
{
    public function update(User $user, mixed $record = null): bool
    {
        return false;
    }

    public function replicate(User $user, mixed $record = null): bool
    {
        return false;
    }

    public function reorder(User $user): bool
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
