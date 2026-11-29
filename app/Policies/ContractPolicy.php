<?php

namespace App\Policies;

use App\Domain\Identity\Authorizer;
use App\Models\Contract;
use App\Models\User;

class ContractPolicy
{
    public const READERS = ['contract.manage', 'award.approve', 'budget.obligate', 'budget.certify', 'procurement.manage', 'bac.recommend', 'audit.read'];

    public static function canRead(User $user): bool
    {
        if ($user->is_admin && $user->is_active) {
            return true;
        }
        $authorizer = app(Authorizer::class);

        return collect(self::READERS)->contains(fn (string $p) => $authorizer->holdsAnywhere($user, $p));
    }

    public function viewAny(User $user): bool
    {
        return self::canRead($user);
    }

    public function view(User $user, Contract $contract): bool
    {
        return self::canRead($user) && (($user->is_admin && $user->is_active) || $user->agency_id === $contract->agency_id);
    }

    public function create(User $user): bool
    {
        return false; // contracts are drafted from accepted awards
    }

    public function update(User $user, Contract $contract): bool
    {
        return $contract->isEditable() && $user->agency_id === $contract->agency_id && $user->hasPermission('contract.manage');
    }

    public function delete(User $user, Contract $contract): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
