<?php

namespace App\Domain\Receiving;

use App\Domain\Compliance\ConflictDeclarations;
use App\Domain\Contracts\ContractGuard;
use App\Domain\Shared\Quantity;
use App\Domain\Shared\ReferenceNumbers;
use App\Domain\Shared\TransitionStatus;
use App\Domain\Shared\WorkflowViolation;
use App\Enums\DeliveryStatus;
use App\Enums\InspectionResult;
use App\Enums\PurchaseOrderStatus;
use App\Models\AcceptanceReport;
use App\Models\AuditLog;
use App\Models\Delivery;
use App\Models\DeliveryDiscrepancy;
use App\Models\Inspection;
use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Independent inspection and acceptance (docs/07 step 7; docs/14 segregation of duties).
 *
 * - The inspector must not be the person who received the delivery, and must not have declared a
 *   conflict with the supplier.
 * - Every delivered quantity is either accepted or rejected (with a reason). Acceptance can never
 *   exceed what the purchase order still allows, so over-deliveries are rejected.
 * - Acceptance into custody (the IAR) is signed by a supply or property officer other than the
 *   inspector. Only quantities covered by an IAR can be posted to stock in phase 10.
 */
class Inspections
{
    public function __construct(private TransitionStatus $transition, private ReferenceNumbers $numbers) {}

    /** @param  array<int, array{accepted: string, rejected?: string, reason?: ?string}>  $results  keyed by delivery item id */
    public function inspect(User $inspector, Delivery $delivery, array $results, ?string $remarks = null): Inspection
    {
        ContractGuard::require($inspector, 'inspection.accept', $delivery->agency_id);
        if ($inspector->id === $delivery->received_by) {
            throw new WorkflowViolation('The person who received the delivery cannot inspect it.');
        }
        if (ConflictDeclarations::mustRecuse($inspector, $delivery->supplier)) {
            throw new WorkflowViolation('You declared a conflict of interest with this supplier.');
        }

        return DB::transaction(function () use ($inspector, $delivery, $results, $remarks) {
            $locked = Delivery::whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== DeliveryStatus::InspectionPending) {
                throw new WorkflowViolation("The delivery is {$locked->status->label()}, not awaiting inspection.");
            }

            $inspection = Inspection::create([
                'delivery_id' => $locked->id, 'inspected_by' => $inspector->id, 'inspected_at' => now(), 'status' => 'pending', 'remarks' => $remarks,
            ]);
            $acceptedAny = false;
            $rejectedAny = false;
            foreach ($locked->items()->with('purchaseOrderItem')->get() as $line) {
                $r = $results[$line->id] ?? throw new WorkflowViolation("Record the result for {$line->purchaseOrderItem->description}.");
                $accepted = Quantity::toUnits((string) ($r['accepted'] ?? '0'));
                $rejected = Quantity::toUnits((string) ($r['rejected'] ?? '0'));
                if ($accepted < 0 || $rejected < 0 || $accepted + $rejected !== Quantity::toUnits((string) $line->quantity_delivered)) {
                    throw new WorkflowViolation("Accepted and rejected quantities of {$line->purchaseOrderItem->description} must add up to the ".Quantity::format((string) $line->quantity_delivered).' delivered.');
                }
                if ($rejected > 0 && blank($r['reason'] ?? null)) {
                    throw new WorkflowViolation("Give the reason for rejecting {$line->purchaseOrderItem->description}.");
                }
                $allowed = Quantity::toUnits((string) $line->purchaseOrderItem->quantity) - DeliveryQuantities::accepted($line->purchaseOrderItem, $locked->id);
                if ($accepted > $allowed) {
                    throw new WorkflowViolation('Only '.Quantity::format(Quantity::fromUnits(max($allowed, 0)))." of {$line->purchaseOrderItem->description} can still be accepted under the PO; reject the excess.");
                }

                $inspection->items()->create([
                    'delivery_item_id' => $line->id,
                    'quantity_accepted' => Quantity::fromUnits($accepted),
                    'quantity_rejected' => Quantity::fromUnits($rejected),
                    'rejection_reason' => $rejected > 0 ? $r['reason'] : null,
                ]);
                if ($rejected > 0) {
                    DeliveryDiscrepancy::create([
                        'delivery_id' => $locked->id, 'delivery_item_id' => $line->id, 'discrepancy_type' => 'rejected',
                        'quantity' => Quantity::fromUnits($rejected), 'description' => $r['reason'], 'status' => 'open', 'raised_by' => $inspector->id,
                    ]);
                }
                $acceptedAny = $acceptedAny || $accepted > 0;
                $rejectedAny = $rejectedAny || $rejected > 0;
            }

            $result = match (true) {
                ! $acceptedAny => InspectionResult::Rejected,
                $rejectedAny => InspectionResult::PartiallyAccepted,
                default => InspectionResult::Accepted,
            };
            $inspection->forceFill(['status' => 'completed', 'result' => $result])->save();
            ($this->transition)($locked, DeliveryStatus::from($result->value), $inspector, $result === InspectionResult::Accepted ? null : 'See inspection remarks and rejection reasons');
            if ($result === InspectionResult::Rejected) {
                ($this->transition)($locked, DeliveryStatus::DiscrepancyFollowup, $inspector, 'All delivered quantities rejected');
            }
            AuditLog::record('delivery.inspected', $inspection, null, ['result' => $result->value]);

            return $inspection;
        });
    }

    /** Acceptance into custody: issues the IAR and updates the purchase order's delivery status. */
    public function accept(User $custodian, Inspection $inspection): AcceptanceReport
    {
        $delivery = $inspection->delivery;
        ContractGuard::require($custodian, 'stock.accept', $delivery->agency_id);
        if ($custodian->id === $inspection->inspected_by) {
            throw new WorkflowViolation('The inspector cannot also accept the delivery into custody.');
        }

        return DB::transaction(function () use ($custodian, $inspection, $delivery) {
            $locked = Inspection::whereKey($inspection->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'completed' || $locked->result === InspectionResult::Rejected) {
                throw new WorkflowViolation('Only a completed inspection with accepted quantities can be accepted.');
            }
            if (AcceptanceReport::where('inspection_id', $locked->id)->exists()) {
                throw new WorkflowViolation('An IAR was already issued for this inspection.');
            }

            $iar = AcceptanceReport::create([
                'agency_id' => $delivery->agency_id, 'inspection_id' => $locked->id,
                'reference_no' => $this->numbers->next($delivery->agency_id, 'IAR', (int) now()->format('Y')),
                'accepted_by' => $custodian->id, 'accepted_at' => now(),
            ]);
            $this->updatePurchaseOrder($custodian, $delivery->purchaseOrder);
            AuditLog::record('delivery.accepted', $iar, null, ['iar' => $iar->reference_no]);

            return $iar;
        });
    }

    private function updatePurchaseOrder(User $actor, PurchaseOrder $po): void
    {
        $po = PurchaseOrder::whereKey($po->id)->lockForUpdate()->firstOrFail();
        $complete = $po->items()->get()->every(fn ($line) => DeliveryQuantities::accepted($line) >= Quantity::toUnits((string) $line->quantity));
        $target = $complete ? PurchaseOrderStatus::Delivered : PurchaseOrderStatus::PartiallyDelivered;
        if ($po->status === PurchaseOrderStatus::Acknowledged && $target === PurchaseOrderStatus::Delivered) {
            ($this->transition)($po, PurchaseOrderStatus::PartiallyDelivered, $actor);
        }
        if ($po->status !== $target) {
            ($this->transition)($po, $target, $actor);
        }
    }
}
