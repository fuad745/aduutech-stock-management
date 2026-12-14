<?php

namespace App\Policies;

/**
 * Admin: everything. Storekeeper: view/create/update (no delete).
 * Viewer: read-only. See BasePolicy for the rules.
 */
class CustomerPolicy extends BasePolicy
{
}
