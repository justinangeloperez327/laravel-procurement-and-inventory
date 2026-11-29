<?php

namespace App\Enums;

use App\Domain\Shared\HasTransitions;

/** Purchase order lifecycle. */
enum PurchaseOrderStatus: string implements HasTransitions
{
    case Draft = 'draft';
    case Issued = 'issued';
    case Acknowledged = 'acknowledged';
    case PartiallyDelivered = 'partially_delivered';
    case Delivered = 'delivered';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Issued => 'Issued',
            self::Acknowledged => 'Acknowledged',
            self::PartiallyDelivered => 'Partially delivered',
            self::Delivered => 'Delivered',
            self::Closed => 'Closed',
            self::Cancelled => 'Cancelled',
        };
    }

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Issued, self::Cancelled],
            self::Issued => [self::Acknowledged, self::Cancelled],
            self::Acknowledged => [self::PartiallyDelivered, self::Delivered, self::Cancelled],
            self::PartiallyDelivered => [self::Delivered],
            self::Delivered => [self::Closed],
            self::Closed, self::Cancelled => [],
        };
    }

    public function requiresReason(): bool
    {
        return in_array($this, [self::Cancelled], true);
    }
}
