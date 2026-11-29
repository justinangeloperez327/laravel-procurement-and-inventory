<?php

namespace App\Domain\Contracts;

use App\Domain\Budget\BudgetLedger;
use App\Domain\Procurement\CreateProcurementProject;
use App\Domain\Shared\Money;
use App\Domain\Shared\WorkflowViolation;
use App\Enums\ContractStatus;
use App\Models\AuditLog;
use App\Models\BudgetAllocation;
use App\Models\BudgetObligation;
use App\Models\BudgetReservation;
use App\Models\Contract;
use App\Models\ContractAmendment;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Obligation of funds for a signed contract (docs/09: reservation → obligation).
 *
 * The contract amount is apportioned over the purchase requests whose lines it covers, in proportion
 * to their share of the ABC (exact arithmetic in PostgreSQL; the last request takes the rounding
 * remainder). For each request the active reservation is marked converted and an obligation is
 * created on the same allotment. If some of the request's lines are not yet in any active
 * procurement, a new reservation is made for them, so they stay funded. Savings (contract below the
 * estimate) return to the allotment's available balance.
 */
class ContractObligations
{
    public function __construct(private BudgetLedger $ledger) {}

    public function obligate(User $actor, Contract $contract, string $orsBursReference, string $idempotencyKey): array
    {
        ContractGuard::require($actor, 'budget.obligate', $contract->agency_id);
        if (blank($orsBursReference)) {
            throw new WorkflowViolation('The ORS/BURS reference is required.');
        }

        return DB::transaction(function () use ($actor, $contract, $orsBursReference, $idempotencyKey) {
            $existing = BudgetObligation::where('idempotency_key', 'like', "{$idempotencyKey}:%")->get();
            if ($existing->isNotEmpty()) {
                return $existing->all();
            }
            $locked = Contract::whereKey($contract->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== ContractStatus::Signed) {
                throw new WorkflowViolation('Funds are obligated for a signed contract before the notice to proceed.');
            }
            if (BudgetObligation::where('contract_id', $locked->id)->whereNull('contract_amendment_id')->where('status', 'active')->exists()) {
                throw new WorkflowViolation('This contract is already obligated.');
            }

            $project = $locked->contractAward->procurementProject;
            $shares = DB::table('procurement_project_items as ppi')
                ->join('purchase_request_items as pri', 'pri.id', '=', 'ppi.purchase_request_item_id')
                ->where('ppi.procurement_project_id', $project->id)
                ->when($locked->contractAward->procurement_lot_id, fn ($q) => $q->where('ppi.procurement_lot_id', $locked->contractAward->procurement_lot_id))
                ->groupBy('pri.purchase_request_id')
                ->orderBy('pri.purchase_request_id')
                ->selectRaw('pri.purchase_request_id AS pr_id, SUM(ppi.approved_budget) AS abc')
                ->get();
            $abcTotal = (string) $shares->sum(fn ($s) => Money::toCents((string) $s->abc));
            $contractCents = Money::toCents((string) $locked->contract_amount);

            $reservations = BudgetReservation::whereIn('purchase_request_id', $shares->pluck('pr_id'))->where('status', BudgetReservation::STATUS_ACTIVE)->get()->keyBy('purchase_request_id');
            foreach ($shares as $share) {
                if (! $reservations->has($share->pr_id)) {
                    throw new WorkflowViolation('Purchase request #'.$share->pr_id.' has no active budget reservation.');
                }
            }
            // Lock the allotments in ID order to avoid deadlocks.
            BudgetAllocation::whereKey($reservations->pluck('budget_allocation_id')->unique())->orderBy('id')->lockForUpdate()->get();

            $obligations = [];
            $assigned = 0;
            foreach ($shares->values() as $i => $share) {
                $last = $i === $shares->count() - 1;
                $amount = $last ? $contractCents - $assigned : (int) DB::selectOne('SELECT floor(?::numeric * ?::numeric / ?::numeric) AS v',
                    [$contractCents, Money::toCents((string) $share->abc), $abcTotal])->v;
                $assigned += $amount;
                $reservation = $reservations[$share->pr_id];

                $reservation->forceFill(['status' => BudgetReservation::STATUS_CONVERTED, 'released_at' => now(), 'released_by' => $actor->id,
                    'release_reason' => "Converted to obligation for {$locked->reference_no}"])->save();
                $obligations[] = BudgetObligation::create([
                    'budget_allocation_id' => $reservation->budget_allocation_id,
                    'budget_reservation_id' => $reservation->id,
                    'contract_id' => $locked->id,
                    'ors_burs_reference' => $orsBursReference,
                    'amount' => Money::fromCents($amount),
                    'obligated_by' => $actor->id,
                    'obligated_at' => now(),
                    'status' => 'active',
                    'idempotency_key' => "{$idempotencyKey}:{$i}",
                ]);
                $this->reReserveRemainder($actor, PurchaseRequest::findOrFail($share->pr_id), $reservation, "{$idempotencyKey}:rest:{$i}");
            }

            foreach ($reservations->pluck('budget_allocation_id')->unique() as $allocationId) {
                if ($this->ledger->balance(BudgetAllocation::findOrFail($allocationId))->available() < 0) {
                    throw new WorkflowViolation('The obligation would overdraw an allotment.');
                }
            }
            AuditLog::record('contract.obligated', $locked, null, ['ors_burs' => $orsBursReference, 'amount' => $locked->contract_amount]);

            return $obligations;
        });
    }

    /** Additional obligation for an approved additive variation; applies the amendment once funded. */
    public function obligateAmendment(User $actor, ContractAmendment $amendment, BudgetAllocation $allocation, string $orsBursReference, string $idempotencyKey): BudgetObligation
    {
        $contract = $amendment->contract;
        ContractGuard::require($actor, 'budget.obligate', $contract->agency_id);
        if (blank($orsBursReference)) {
            throw new WorkflowViolation('The ORS/BURS reference is required.');
        }

        return DB::transaction(function () use ($actor, $amendment, $contract, $allocation, $orsBursReference, $idempotencyKey) {
            if ($existing = BudgetObligation::where('idempotency_key', $idempotencyKey)->first()) {
                return $existing;
            }
            $locked = ContractAmendment::whereKey($amendment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'approved' || Money::toCents((string) $locked->amount_change) <= 0) {
                throw new WorkflowViolation('Only an approved additive amendment needs an additional obligation.');
            }
            $allot = BudgetAllocation::whereKey($allocation->id)->lockForUpdate()->firstOrFail();
            if (! $allot->isApproved() || $allot->agency_id !== $contract->agency_id) {
                throw new WorkflowViolation('Choose an approved allotment of the agency.');
            }
            $cents = Money::toCents((string) $locked->amount_change);
            if ($cents > $this->ledger->balance($allot)->available()) {
                throw new WorkflowViolation("Insufficient funds in {$allot->reference_no} for the variation.");
            }

            $obligation = BudgetObligation::create([
                'budget_allocation_id' => $allot->id, 'contract_id' => $contract->id, 'contract_amendment_id' => $locked->id,
                'ors_burs_reference' => $orsBursReference, 'amount' => Money::fromCents($cents), 'obligated_by' => $actor->id,
                'obligated_at' => now(), 'status' => 'active', 'idempotency_key' => $idempotencyKey,
            ]);
            app(ContractAmendments::class)->apply($locked);

            return $obligation;
        });
    }

    private function reReserveRemainder(User $actor, PurchaseRequest $pr, BudgetReservation $old, string $key): void
    {
        $unprocured = $pr->items()->get()->reject(fn ($line) => CreateProcurementProject::lineInActiveProject($line->id))->sum(fn ($line) => Money::toCents((string) $line->estimated_total));
        if ($unprocured <= 0) {
            return;
        }
        BudgetReservation::create([
            'budget_allocation_id' => $old->budget_allocation_id, 'purchase_request_id' => $pr->id, 'amount' => Money::fromCents($unprocured),
            'status' => BudgetReservation::STATUS_ACTIVE, 'reserved_by' => $actor->id, 'reserved_at' => now(), 'idempotency_key' => $key,
        ]);
    }
}
