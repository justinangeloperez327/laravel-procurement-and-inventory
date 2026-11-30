<?php

namespace App\Domain\Receiving;

use App\Domain\Shared\Quantity;
use App\Enums\DeliveryStatus;
use App\Models\InspectionItem;
use App\Models\PurchaseOrderItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Ordered, accepted and pending quantities per purchase order line (integer units). */
final class DeliveryQuantities
{
    public static function accepted(PurchaseOrderItem $line, ?int $exceptDeliveryId = null): int
    {
        $sum = DB::table('inspection_items as ii')
            ->join('inspections as i', 'i.id', '=', 'ii.inspection_id')
            ->join('delivery_items as di', 'di.id', '=', 'ii.delivery_item_id')
            ->where('di.purchase_order_item_id', $line->id)
            ->where('i.status', 'completed')
            ->when($exceptDeliveryId, fn ($q) => $q->where('di.delivery_id', '!=', $exceptDeliveryId))
            ->sum('ii.quantity_accepted');

        return Quantity::toUnits((string) $sum);
    }

    /** Delivered but not yet inspected. */
    public static function pending(PurchaseOrderItem $line): int
    {
        $sum = DB::table('delivery_items as di')
            ->join('deliveries as d', 'd.id', '=', 'di.delivery_id')
            ->where('di.purchase_order_item_id', $line->id)
            ->whereIn('d.status', [DeliveryStatus::Received->value, DeliveryStatus::InspectionPending->value])
            ->sum('di.quantity_delivered');

        return Quantity::toUnits((string) $sum);
    }

    /** What can still be delivered and accepted against the line. */
    public static function remaining(PurchaseOrderItem $line): int
    {
        return Quantity::toUnits((string) $line->quantity) - self::accepted($line) - self::pending($line);
    }

    /**
     * Inspection lines whose accepted quantity is covered by an IAR and not yet posted to stock: the
     * only quantities phase 10 may post (docs/16 "Partial failed inspection → only accepted quantity
     * may post").
     *
     * @return Builder<InspectionItem>
     */
    public static function postable(): Builder
    {
        return InspectionItem::query()
            ->where('quantity_accepted', '>', 0)
            ->whereHas('inspection', fn ($q) => $q->where('status', 'completed')->whereHas('acceptanceReport'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('stock_movements')->whereColumn('stock_movements.inspection_item_id', 'inspection_items.id'));
    }
}
