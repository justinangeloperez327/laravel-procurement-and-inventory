<?php

namespace App\Domain\Contracts;

use App\Domain\Shared\Money;
use App\Domain\Shared\ReferenceNumbers;
use App\Domain\Shared\TransitionStatus;
use App\Domain\Shared\WorkflowViolation;
use App\Enums\ContractStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\AuditLog;
use App\Models\Contract;
use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Purchase orders under an ongoing contract (after the notice to proceed). Quantities per contract
 * line can be ordered across several POs but never beyond the contracted quantity; prices come from
 * the contract.
 */
class PurchaseOrders
{
    public function __construct(private ReferenceNumbers $numbers, private TransitionStatus $transition) {}

    /** @param  array<int, string>|null  $quantities  contract item id => quantity; null orders everything remaining */
    public function issue(User $actor, Contract $contract, string $deliveryDueOn, string $deliveryPlace, ?array $quantities = null): PurchaseOrder
    {
        ContractGuard::require($actor, 'contract.manage', $contract->agency_id);
        if ($contract->status !== ContractStatus::Ongoing) {
            throw new WorkflowViolation('Purchase orders are issued after the notice to proceed.');
        }

        return DB::transaction(function () use ($actor, $contract, $deliveryDueOn, $deliveryPlace, $quantities) {
            Contract::whereKey($contract->id)->lockForUpdate()->first();
            $po = PurchaseOrder::create([
                'agency_id' => $contract->agency_id, 'contract_id' => $contract->id, 'contract_award_id' => $contract->contract_award_id,
                'supplier_id' => $contract->supplier_id,
                'reference_no' => $this->numbers->next($contract->agency_id, 'PO', (int) now()->format('Y')),
                'issued_on' => now()->toDateString(), 'delivery_due_on' => $deliveryDueOn, 'delivery_place' => $deliveryPlace,
                'total_amount' => 0, 'status' => PurchaseOrderStatus::Draft, 'issued_by' => $actor->id,
            ]);

            $lines = 0;
            foreach ($contract->items()->get() as $item) {
                $ordered = (string) DB::table('purchase_order_items as poi')->join('purchase_orders as po', 'po.id', '=', 'poi.purchase_order_id')
                    ->where('poi.contract_item_id', $item->id)->where('po.status', '!=', PurchaseOrderStatus::Cancelled->value)->sum('poi.quantity');
                $remaining = (string) DB::selectOne('SELECT ?::numeric - ?::numeric AS r', [$item->quantity, $ordered])->r;
                $qty = $quantities === null ? $remaining : ($quantities[$item->id] ?? '0');
                if ((float) $qty <= 0) {
                    continue;
                }
                if (! ContractGuard::gte($remaining, '1', (string) $qty, '1')) {
                    throw new WorkflowViolation("Only {$remaining} of {$item->description} remain to be ordered.");
                }
                $po->items()->create([
                    'contract_item_id' => $item->id, 'item_id' => $item->item_id, 'description' => $item->description,
                    'unit_of_measure_id' => $item->unit_of_measure_id, 'quantity' => $qty, 'unit_price' => $item->unit_price,
                ]);
                $lines++;
            }
            if ($lines === 0) {
                throw new WorkflowViolation('Nothing remains to be ordered under this contract.');
            }

            DB::update('UPDATE purchase_orders SET total_amount = (SELECT COALESCE(SUM(total), 0) FROM purchase_order_items WHERE purchase_order_id = purchase_orders.id) WHERE id = ?', [$po->id]);
            ($this->transition)($po->fresh(), PurchaseOrderStatus::Issued, $actor);
            AuditLog::record('purchase_order.issued', $po, null, ['total' => $po->fresh()->total_amount]);

            return $po->fresh();
        });
    }

    public function acknowledge(User $actor, PurchaseOrder $po, ?string $acknowledgedAt = null): PurchaseOrder
    {
        ContractGuard::require($actor, 'contract.manage', $po->agency_id);
        ($this->transition)($po, PurchaseOrderStatus::Acknowledged, $actor, null);
        $po->forceFill(['acknowledged_at' => $acknowledgedAt ?? now()])->save();

        return $po;
    }

    public function cancel(User $actor, PurchaseOrder $po, string $reason): PurchaseOrder
    {
        ContractGuard::require($actor, 'contract.manage', $po->agency_id);

        return ($this->transition)($po, PurchaseOrderStatus::Cancelled, $actor, $reason);
    }

    public static function orderedTotal(Contract $contract): string
    {
        return Money::fromCents(Money::toCents((string) PurchaseOrder::where('contract_id', $contract->id)
            ->where('status', '!=', PurchaseOrderStatus::Cancelled)->sum('total_amount')));
    }
}
