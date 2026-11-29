<?php

namespace App\Domain\Contracts;

use App\Domain\Shared\WorkflowViolation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class ContractGuard
{
    public static function require(User $actor, string $permission, int $agencyId): void
    {
        if (! $actor->hasPermission($permission)) {
            throw new WorkflowViolation("You do not hold {$permission}.");
        }
        if ($actor->agency_id !== $agencyId) {
            throw new WorkflowViolation('The record belongs to another agency.');
        }
    }

    /** Compares two exact decimals in PostgreSQL: is $a * $factorA >= $b * $factorB ? */
    public static function gte(string $a, string $factorA, string $b, string $factorB): bool
    {
        return (bool) DB::selectOne(
            'SELECT (?::numeric * ?::numeric) >= (?::numeric * ?::numeric) AS ok', [$a, $factorA, $b, $factorB],
        )->ok;
    }
}
