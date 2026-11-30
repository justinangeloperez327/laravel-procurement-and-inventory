<?php

namespace App\Domain\Receiving;

use App\Domain\Contracts\ContractGuard;
use App\Domain\Shared\Quantity;
use App\Domain\Shared\TransitionStatus;
use App\Domain\Shared\WorkflowViolation;
use App\Enums\DeliveryStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\AuditLog;
use App\Models\Delivery;
use App\Models\DeliveryDiscrepancy;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Receipt of a delivery against a purchase order (docs/07 step 7; docs/10). Receiving records what
 * arrived; it does not accept anything. Quantities beyond what the PO still allows are recorded and
 * flagged as over-delivery, and late deliveries are flagged for liquidated damages review.
 */
class Deliveries
{
    public function __construct(private TransitionStatus $transition) {}

    /**
     * @param  array<int, array{quantity: string, lot_number?: ?string, expiry_date?: ?string, serial_numbers?: list<string>, remarks?: ?string}>  $lines  keyed by PO item id
     */
    public function record(User $receiver, PurchaseOrder $po, Warehouse $warehouse, string $deliveryReceipt, array $lines, ?string $deliveredAt = null): Delivery
    {
        ContractGuard::require($receiver, 'delivery.receive', $po->agency_id);
        if (! in_array($po->status, [PurchaseOrderStatus::Acknowledged, PurchaseOrderStatus::PartiallyDelivered], true)) {
            throw new WorkflowViolation("Deliveries are received against an acknowledged purchase order (this one is {$po->status->label()}).");
        }
        if ($warehouse->agency_id !== $po->agency_id || ! $warehouse->is_active) {
            throw new WorkflowViolation('Choose an active warehouse of the agency.');
        }
        if (blank($deliveryReceipt)) {
            throw new WorkflowViolation("The supplier's delivery receipt number is required.");
        }

        return DB::transaction(function () use ($receiver, $po, $warehouse, $deliveryReceipt, $lines, $deliveredAt) {
            PurchaseOrder::whereKey($po->id)->lockForUpdate()->first();
            $poLines = $po->items()->with('item')->get()->keyBy('id');
            $lines = array_filter($lines, fn ($l) => Quantity::toUnits((string) ($l['quantity'] ?? '0')) > 0);
            if ($lines === []) {
                throw new WorkflowViolation('Record at least one delivered quantity.');
            }
            foreach (array_keys($lines) as $id) {
                if (! $poLines->has($id)) {
                    throw new WorkflowViolation('A delivered line does not belong to this purchase order.');
                }
            }

            $delivered = Carbon::parse($deliveredAt ?? now());
            $delivery = Delivery::create([
                'agency_id' => $po->agency_id, 'purchase_order_id' => $po->id, 'supplier_id' => $po->supplier_id, 'warehouse_id' => $warehouse->id,
                'reference_no' => $deliveryReceipt, 'delivered_at' => $delivered, 'received_by' => $receiver->id, 'received_at' => now(),
                'status' => DeliveryStatus::Scheduled,
            ]);

            foreach ($lines as $poItemId => $line) {
                $poLine = $poLines[$poItemId];
                $this->validateTracking($poLine->item, $line, $poLine->description);
                $remaining = DeliveryQuantities::remaining($poLine);
                $item = $delivery->items()->create([
                    'purchase_order_item_id' => $poItemId,
                    'quantity_delivered' => $line['quantity'],
                    'lot_number' => $line['lot_number'] ?? null,
                    'expiry_date' => $line['expiry_date'] ?? null,
                    'serial_numbers' => $line['serial_numbers'] ?? null,
                    'remarks' => $line['remarks'] ?? null,
                ]);
                $excess = Quantity::toUnits((string) $line['quantity']) - max($remaining, 0);
                if ($excess > 0) {
                    DeliveryDiscrepancy::create([
                        'delivery_id' => $delivery->id, 'delivery_item_id' => $item->id, 'discrepancy_type' => 'overdelivery',
                        'quantity' => Quantity::fromUnits($excess), 'status' => 'open', 'raised_by' => $receiver->id,
                        'description' => 'Delivered '.Quantity::format((string) $line['quantity'])." of {$poLine->description}; only ".Quantity::format(Quantity::fromUnits(max($remaining, 0))).' remained on the PO.',
                    ]);
                }
            }

            if ($po->delivery_due_on && $delivered->startOfDay()->gt($po->delivery_due_on)) {
                DeliveryDiscrepancy::create([
                    'delivery_id' => $delivery->id, 'discrepancy_type' => 'late', 'status' => 'open', 'raised_by' => $receiver->id,
                    'description' => "Delivered on {$delivered->toDateString()}, after the due date {$po->delivery_due_on->toDateString()}. Review for liquidated damages.",
                ]);
            }

            ($this->transition)($delivery, DeliveryStatus::Received, $receiver);
            ($this->transition)($delivery, DeliveryStatus::InspectionPending, $receiver);
            AuditLog::record('delivery.received', $delivery, null, ['po' => $po->reference_no, 'dr' => $deliveryReceipt]);

            return $delivery;
        });
    }

    private function validateTracking(?Item $item, array $line, string $description): void
    {
        if ($item === null) {
            return;
        }
        if ($item->is_lot_tracked && blank($line['lot_number'] ?? null)) {
            throw new WorkflowViolation("{$description} is lot-tracked; record the lot number.");
        }
        if ($item->tracks_expiry) {
            if (blank($line['expiry_date'] ?? null)) {
                throw new WorkflowViolation("{$description} tracks expiry; record the expiry date.");
            }
            if (Carbon::parse($line['expiry_date'])->isPast()) {
                throw new WorkflowViolation("{$description} is already expired.");
            }
        }
        if ($item->is_serialized) {
            $serials = array_values(array_filter(array_map('trim', $line['serial_numbers'] ?? [])));
            if (! Quantity::isWhole((string) $line['quantity']) || count($serials) !== intdiv(Quantity::toUnits((string) $line['quantity']), 10000)) {
                throw new WorkflowViolation("{$description} is serialized; record one serial number per unit.");
            }
            if (count(array_unique($serials)) !== count($serials)) {
                throw new WorkflowViolation("Duplicate serial numbers for {$description}.");
            }
            $taken = DB::table('delivery_items as di')->join('purchase_order_items as poi', 'poi.id', '=', 'di.purchase_order_item_id')
                ->where('poi.item_id', $item->id)
                ->where(fn ($q) => collect($serials)->each(fn ($s) => $q->orWhereRaw('di.serial_numbers @> ?::jsonb', [json_encode([$s])])))
                ->exists();
            if ($taken) {
                throw new WorkflowViolation("A serial number of {$description} was already received.");
            }
        }
    }
}
