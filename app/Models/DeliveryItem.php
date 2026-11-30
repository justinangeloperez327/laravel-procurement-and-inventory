<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class DeliveryItem extends Model
{
    use Auditable, HasFactory;

    /** What was delivered is a receipt record; corrections are discrepancies, not edits. */
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Delivered quantities cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Delivery lines cannot be deleted.'));
    }

    protected $table = 'delivery_items';

    protected $fillable = [
        'delivery_id',
        'purchase_order_item_id',
        'quantity_delivered',
        'lot_number',
        'expiry_date',
        'serial_numbers',
        'remarks',
    ];

    protected function casts(): array
    {
        return [
            'quantity_delivered' => 'decimal:4',
            'expiry_date' => 'date',
            'serial_numbers' => 'array',
        ];
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class, 'delivery_id');
    }

    public function purchaseOrderItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class, 'purchase_order_item_id');
    }
}
