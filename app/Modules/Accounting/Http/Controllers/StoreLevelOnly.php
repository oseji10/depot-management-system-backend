<?php

namespace App\Modules\Accounting\Http;

use App\Support\Tenancy\AccessScope;

/**
 * The books belong to the whole depot. A branch-level user could only see part of an entry, which would make
 * every total wrong, so the accounting screens are for store-level users and the platform admin.
 */
trait StoreLevelOnly
{
    protected function guardStoreLevel(): int
    {
        $access = app(AccessScope::class);

        // Accountants keep the books for the whole business even when their login is tied to a branch.
        $accountant = $access->isAccountant();
        abort_if($access->isBranchLocked() && ! $accountant, 403, 'Accounting is only available to head-office users and accountants.');

        // The books are for the whole business: an owner who picked one branch in the switcher still sees every entry.
        $access->widenToWholeBusiness($accountant);

        return $access->requireStoreId();
    }
}
