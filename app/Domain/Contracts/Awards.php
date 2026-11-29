<?php

namespace App\Domain\Contracts;

use App\Domain\Bidding\Disputes;
use App\Domain\Compliance\ConflictDeclarations;
use App\Domain\Shared\Money;
use App\Domain\Shared\ReferenceNumbers;
use App\Domain\Shared\TransitionStatus;
use App\Domain\Shared\WorkflowViolation;
use App\Domain\Suppliers\SupplierEligibility;
use App\Enums\ProcurementProjectStatus;
use App\Models\AuditLog;
use App\Models\BacResolution;
use App\Models\ContractAward;
use App\Models\PostQualification;
use App\Models\ProcurementProject;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Award (L-09): prepared from the post-qualified offer and the BAC recommendation, decided by the
 * HoPE, then the notice of award is issued and accepted by the supplier.
 *
 * Award is refused while a protest or a request for reconsideration is pending (docs/16 "Pending
 * award-blocking protest → stop award"), when the supplier is no longer eligible, or when the amount
 * exceeds the ABC.
 */
class Awards
{
    public function __construct(
        private ReferenceNumbers $numbers,
        private TransitionStatus $transition,
        private SupplierEligibility $eligibility,
    ) {}

    public function prepare(User $actor, ProcurementProject $project): ContractAward
    {
        ContractGuard::require($actor, 'contract.manage', $project->agency_id);
        if ($project->status !== ProcurementProjectStatus::Recommended) {
            throw new WorkflowViolation('An award is prepared only after the BAC recommends it.');
        }

        return DB::transaction(function () use ($actor, $project) {
            $project->newQuery()->whereKey($project->id)->lockForUpdate()->first();
            if (ContractAward::where('procurement_project_id', $project->id)->whereIn('status', ['pending_approval', 'approved', 'accepted'])->exists()) {
                throw new WorkflowViolation('This project already has an award in progress.');
            }
            $pq = PostQualification::where('procurement_project_id', $project->id)->where('result', 'passed')->latest('id')->firstOrFail();
            $resolution = BacResolution::where('procurement_project_id', $project->id)->where('resolution_type', 'recommend_award')->latest('id')->firstOrFail();
            $amount = (string) ($pq->bid_id ? $pq->bid->bid_amount : $pq->quotation->total_amount);
            if (Money::toCents($amount) > Money::toCents((string) $project->approved_budget)) {
                throw new WorkflowViolation('The offer exceeds the ABC of '.Money::format((string) $project->approved_budget).' and cannot be awarded.');
            }

            return ContractAward::create([
                'procurement_project_id' => $project->id,
                'procurement_lot_id' => $pq->procurement_lot_id,
                'supplier_id' => $pq->supplier_id,
                'bac_resolution_id' => $resolution->id,
                'awarded_bid_id' => $pq->bid_id,
                'awarded_quotation_id' => $pq->quotation_id,
                'awarded_amount' => $amount,
                'status' => 'pending_approval',
                'prepared_by' => $actor->id,
            ]);
        });
    }

    public function approve(User $hope, ContractAward $award, ?string $remarks = null): ContractAward
    {
        $project = $award->procurementProject;
        $this->assertHope($hope, $award, $project);

        return DB::transaction(function () use ($hope, $award, $project, $remarks) {
            $locked = $this->lockPending($award);
            if (Disputes::blocksAward($project)) {
                throw new WorkflowViolation('A protest is pending. Award must wait for its resolution.');
            }
            if ($project->reconsiderationRequests()->where('status', 'filed')->exists()) {
                throw new WorkflowViolation('A request for reconsideration is pending. Award must wait for the BAC decision.');
            }
            $this->eligibility->assert($locked->supplier);

            $locked->forceFill(['status' => 'approved', 'approved_by' => $hope->id, 'approved_at' => now(), 'decision_remarks' => $remarks])->save();
            ($this->transition)($project, ProcurementProjectStatus::Awarded, $hope, 'Award approved by the HoPE');
            AuditLog::record('award.approved', $locked, null, ['supplier' => $locked->supplier->name, 'amount' => $locked->awarded_amount]);

            return $locked;
        });
    }

    /** The HoPE disapproves the recommendation; the procurement fails and can be re-procured. */
    public function disapprove(User $hope, ContractAward $award, string $reason): ContractAward
    {
        $project = $award->procurementProject;
        $this->assertHope($hope, $award, $project);
        if (blank($reason)) {
            throw new WorkflowViolation('State the grounds for disapproval.');
        }

        return DB::transaction(function () use ($hope, $award, $project, $reason) {
            $locked = $this->lockPending($award);
            $locked->forceFill(['status' => 'cancelled', 'decision_remarks' => $reason])->save();
            ($this->transition)($project, ProcurementProjectStatus::Failed, $hope, "Award disapproved: {$reason}");

            return $locked;
        });
    }

    public function issueNotice(User $actor, ContractAward $award): ContractAward
    {
        ContractGuard::require($actor, 'contract.manage', $award->procurementProject->agency_id);
        if ($award->status !== 'approved' || $award->notice_of_award_at !== null) {
            throw new WorkflowViolation('A notice of award is issued once, after approval.');
        }
        $award->forceFill([
            'noa_reference' => $this->numbers->next($award->procurementProject->agency_id, 'NOA', (int) now()->format('Y')),
            'notice_of_award_at' => now(),
        ])->save();
        AuditLog::record('award.noa_issued', $award, null, ['noa' => $award->noa_reference]);

        return $award;
    }

    public function recordAcceptance(User $actor, ContractAward $award, ?string $acceptedAt = null): ContractAward
    {
        ContractGuard::require($actor, 'contract.manage', $award->procurementProject->agency_id);
        if ($award->status !== 'approved' || $award->notice_of_award_at === null) {
            throw new WorkflowViolation('Record acceptance after the notice of award is issued.');
        }
        $award->forceFill(['status' => 'accepted', 'noa_accepted_at' => $acceptedAt ?? now()])->save();
        AuditLog::record('award.noa_accepted', $award);

        return $award;
    }

    private function assertHope(User $hope, ContractAward $award, ProcurementProject $project): void
    {
        ContractGuard::require($hope, 'award.approve', $project->agency_id);
        if ($hope->id === $award->prepared_by) {
            throw new WorkflowViolation('The preparer of the award cannot approve it.');
        }
        if (! ConflictDeclarations::hasDeclared($hope, $project)) {
            throw new WorkflowViolation("Declare whether you have a conflict of interest in {$project->reference_no} first.");
        }
        if (ConflictDeclarations::mustRecuse($hope, $project) || ConflictDeclarations::mustRecuse($hope, $award->supplier)) {
            throw new WorkflowViolation('You declared a conflict of interest and must recuse; the award needs another authorized official.');
        }
    }

    private function lockPending(ContractAward $award): ContractAward
    {
        $locked = ContractAward::whereKey($award->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== 'pending_approval') {
            throw new WorkflowViolation("The award is {$locked->status}.");
        }

        return $locked;
    }
}
