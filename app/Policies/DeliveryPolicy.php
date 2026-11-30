<?php

namespace App\Policies;

use App\Domain\Identity\Authorizer;
use App\Models\Delivery;
use App\Models\User;

class DeliveryPolicy
{
    public const READERS = ['delivery.receive', 'inspection.accept', 'stock.accept', 'contract.manage', 'inventory.issue', 'invoice.process', 'audit.read'];

    public function viewAny(User $user): bool
    {
        if ($user->is_admin && $user->is_active) {
            return true;
        }
        $authorizer = app(Authorizer::class);

        return collect(self::READERS)->contains(fn (string $p) => $authorizer->holdsAnywhere($user, $p));
    }

    public function view(User $user, Delivery $delivery): bool
    {
        return $this->viewAny($user) && (($user->is_admin && $user->is_active) || $user->agency_id === $delivery->agency_id);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('delivery.receive');
    }

    public function update(User $user, Delivery $delivery): bool
    {
        return false;
    }

    public function delete(User $user, Delivery $delivery): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
