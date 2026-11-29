<?php

namespace App\Policies;

use App\Models\PurchaseOrder;
use App\Models\User;

class PurchaseOrderPolicy
{
    public function viewAny(User $user): bool
    {
        return ContractPolicy::canRead($user) || $user->hasPermission('delivery.receive') || $user->hasPermission('inspection.accept');
    }

    public function view(User $user, PurchaseOrder $po): bool
    {
        return $this->viewAny($user) && (($user->is_admin && $user->is_active) || $user->agency_id === $po->agency_id);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, PurchaseOrder $po): bool
    {
        return false;
    }

    public function delete(User $user, PurchaseOrder $po): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
