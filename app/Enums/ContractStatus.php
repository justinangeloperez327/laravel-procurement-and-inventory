<?php

namespace App\Enums;

use App\Domain\Shared\HasTransitions;

/** Contract lifecycle. */
enum ContractStatus: string implements HasTransitions
{
    case Draft = 'draft';
    case Signed = 'signed';
    case Ongoing = 'ongoing';
    case Completed = 'completed';
    case Terminated = 'terminated';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Signed => 'Signed',
            self::Ongoing => 'Ongoing',
            self::Completed => 'Completed',
            self::Terminated => 'Terminated',
            self::Cancelled => 'Cancelled',
        };
    }

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Signed, self::Cancelled],
            self::Signed => [self::Ongoing, self::Terminated, self::Cancelled],
            self::Ongoing => [self::Completed, self::Terminated],
            self::Completed, self::Terminated, self::Cancelled => [],
        };
    }

    public function requiresReason(): bool
    {
        return in_array($this, [self::Terminated, self::Cancelled], true);
    }
}
