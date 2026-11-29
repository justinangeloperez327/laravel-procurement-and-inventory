<?php

namespace App\Domain\Contracts;

use App\Domain\Documents\DocumentStore;
use App\Domain\Regulatory\RuleBook;
use App\Domain\Shared\Money;
use App\Domain\Shared\ReferenceNumbers;
use App\Domain\Shared\TransitionStatus;
use App\Domain\Shared\WorkflowViolation;
use App\Enums\ContractStatus;
use App\Enums\DocumentClassification;
use App\Enums\ProcurementProjectStatus;
use App\Models\AuditLog;
use App\Models\BudgetObligation;
use App\Models\Contract;
use App\Models\ContractAward;
use App\Models\ContractSecurity;
use App\Models\Document;
use App\Models\SupplierPerformance;
use App\Models\User;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Contract lifecycle (L-09, L-13): draft from an accepted award → performance security → signing by
 * the HoPE → obligation of funds (ContractObligations) → notice to proceed.
 *
 * Signing needs an accepted performance security that covers the contract period and meets the
 * minimum in the approved PERFORMANCE-SECURITY rule for its form (docs/16 "Missing required security →
 * prevent the contract transition"). Percentages are rule data, never hardcoded: e.g. conditions
 * {"min_percent_cash": "5", "min_percent_surety_bond": "30"}.
 */
class Contracts
{
    public const SECURITY_RULE = 'PERFORMANCE-SECURITY';

    public const SECURITY_FORMS = [
        'cash' => 'Cash or cashier\'s/manager\'s check',
        'bank_draft' => 'Bank draft / guarantee',
        'irrevocable_loc' => 'Irrevocable letter of credit',
        'surety_bond' => 'Surety bond',
    ];

    public function __construct(
        private ReferenceNumbers $numbers,
        private TransitionStatus $transition,
        private RuleBook $rules,
        private DocumentStore $documents,
    ) {}

    public function draft(User $actor, ContractAward $award, string $title, string $endOn): Contract
    {
        $project = $award->procurementProject;
        ContractGuard::require($actor, 'contract.manage', $project->agency_id);
        if ($award->status !== 'accepted') {
            throw new WorkflowViolation('A contract is drafted after the supplier accepts the notice of award.');
        }

        return DB::transaction(function () use ($actor, $award, $project, $title, $endOn) {
            if (Contract::where('contract_award_id', $award->id)->whereNot('status', ContractStatus::Cancelled)->lockForUpdate()->exists()) {
                throw new WorkflowViolation('This award already has a contract.');
            }

            $contract = Contract::create([
                'agency_id' => $project->agency_id,
                'contract_award_id' => $award->id,
                'supplier_id' => $award->supplier_id,
                'reference_no' => $this->numbers->next($project->agency_id, 'CON', (int) now()->format('Y')),
                'title' => $title,
                'contract_amount' => $award->awarded_amount,
                'end_on' => $endOn,
                'status' => ContractStatus::Draft,
                'drafted_by' => $actor->id,
            ]);
            $this->proposeItems($contract, $award);

            return $contract;
        });
    }

    /**
     * Pre-fills contract lines: quoted unit prices for quotations; for bids, the ABC unit costs scaled so
     * the lines add up to the awarded amount. The contract manager can adjust them while drafting; the
     * lines must equal the contract amount exactly before signing.
     */
    private function proposeItems(Contract $contract, ContractAward $award): void
    {
        $lines = $award->procurementProject->items()->with('purchaseRequestItem')
            ->when($award->procurement_lot_id, fn ($q) => $q->where('procurement_lot_id', $award->procurement_lot_id))->get();
        $quoted = $award->awarded_quotation_id ? $award->awardedQuotation->items()->get()->keyBy('procurement_project_item_id') : collect();

        foreach ($lines as $line) {
            $source = $line->purchaseRequestItem;
            $unit = $quoted->has($line->id)
                ? (string) $quoted[$line->id]->unit_price
                : (string) DB::selectOne('SELECT round(?::numeric * ?::numeric / NULLIF(?::numeric, 0) / NULLIF(?::numeric, 0), 4) AS u',
                    [$line->approved_budget, $award->awarded_amount, $award->procurementProject->approved_budget, $line->quantity])->u;
            $contract->items()->create([
                'procurement_project_item_id' => $line->id,
                'item_id' => $source->item_id,
                'description' => $source->description,
                'unit_of_measure_id' => $source->unit_of_measure_id,
                'quantity' => $line->quantity,
                'unit_price' => $unit,
            ]);
        }
    }

    /** @param  'performance'|'warranty'  $type */
    public function recordSecurity(User $actor, Contract $contract, string $type, string $form, string $amount, string $validFrom, string $validUntil, ?string $issuer = null, ?string $reference = null, UploadedFile|File|null $file = null): ContractSecurity
    {
        ContractGuard::require($actor, 'contract.manage', $contract->agency_id);
        if (! in_array($type, ['performance', 'warranty'], true) || ! array_key_exists($form, self::SECURITY_FORMS)) {
            throw new WorkflowViolation('Unknown security type or form.');
        }
        if ($validUntil <= $validFrom || Money::toCents($amount) <= 0) {
            throw new WorkflowViolation('Give a positive amount and a validity that ends after it starts.');
        }

        return DB::transaction(function () use ($actor, $contract, $type, $form, $amount, $validFrom, $validUntil, $issuer, $reference, $file) {
            $documentId = null;
            if ($file !== null) {
                $document = Document::create([
                    'agency_id' => $contract->agency_id, 'documentable_type' => $contract->getMorphClass(), 'documentable_id' => $contract->id,
                    'document_type' => "contract.{$type}_security", 'title' => ucfirst($type)." security — {$contract->reference_no}",
                    'classification' => DocumentClassification::Confidential, 'created_by' => $actor->id,
                ]);
                $this->documents->addVersion($document, $file, $actor);
                $documentId = $document->id;
            }

            return ContractSecurity::create([
                'contract_id' => $contract->id, 'security_type' => $type, 'form' => $form, 'issuer' => $issuer, 'reference_no' => $reference,
                'amount' => Money::fromCents(Money::toCents($amount)), 'valid_from' => $validFrom, 'valid_until' => $validUntil,
                'status' => 'submitted', 'document_id' => $documentId, 'recorded_by' => $actor->id,
            ]);
        });
    }

    /** A second officer verifies the security with its issuer before accepting it. */
    public function acceptSecurity(User $actor, ContractSecurity $security): ContractSecurity
    {
        ContractGuard::require($actor, 'contract.manage', $security->contract->agency_id);
        if ($security->recorded_by === $actor->id) {
            throw new WorkflowViolation('The officer who recorded a security may not accept it.');
        }
        if ($security->status !== 'submitted') {
            throw new WorkflowViolation("The security is {$security->status}.");
        }
        $security->forceFill(['status' => 'accepted', 'accepted_by' => $actor->id, 'accepted_at' => now()])->save();
        AuditLog::record('contract.security_accepted', $security, null, ['type' => $security->security_type, 'amount' => $security->amount]);

        return $security;
    }

    public function sign(User $hope, Contract $contract, string $signedOn): Contract
    {
        ContractGuard::require($hope, 'award.approve', $contract->agency_id);

        return DB::transaction(function () use ($hope, $contract, $signedOn) {
            $locked = Contract::whereKey($contract->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== ContractStatus::Draft) {
                throw new WorkflowViolation("The contract is {$locked->status->label()}.");
            }
            $linesTotal = (string) DB::table('contract_items')->where('contract_id', $locked->id)->sum('total');
            if (Money::toCents($linesTotal) !== Money::toCents((string) $locked->contract_amount)) {
                throw new WorkflowViolation(sprintf('Contract lines total %s but the contract amount is %s. Adjust the unit prices.',
                    Money::format($linesTotal), Money::format((string) $locked->contract_amount)));
            }
            $this->assertPerformanceSecurity($locked);

            ($this->transition)($locked, ContractStatus::Signed, $hope);
            $locked->forceFill(['signed_on' => $signedOn, 'signed_by' => $hope->id])->save();
            $project = $locked->contractAward->procurementProject;
            ($this->transition)($project, ProcurementProjectStatus::Contracted, $hope, "Contract {$locked->reference_no} signed");
            AuditLog::record('contract.signed', $locked, null, ['amount' => $locked->contract_amount]);

            return $locked;
        });
    }

    public function assertPerformanceSecurity(Contract $contract): void
    {
        $accepted = ContractSecurity::where('contract_id', $contract->id)->where('security_type', 'performance')->where('status', 'accepted')->get();
        if ($accepted->isEmpty()) {
            throw new WorkflowViolation('An accepted performance security is required before signing.');
        }
        $governing = $contract->contractAward->procurementProject->created_at;
        $rule = $this->rules->effective(self::SECURITY_RULE, $governing);
        if ($rule === null) {
            throw new WorkflowViolation('No approved '.self::SECURITY_RULE.' rule is in effect. Record and approve the required percentages first.');
        }

        $ok = $accepted->contains(function (ContractSecurity $s) use ($contract, $rule) {
            $percent = $rule->conditions["min_percent_{$s->form}"] ?? null;
            $covers = $contract->end_on === null || $s->valid_until->gte($contract->end_on);

            return $percent !== null && $covers
                && ContractGuard::gte((string) $s->amount, '100', (string) $contract->contract_amount, (string) $percent);
        });
        if (! $ok) {
            throw new WorkflowViolation("The performance security must meet the minimum percentage for its form under {$rule->rule_code} v{$rule->version} and remain valid until the contract ends.");
        }
    }

    /** Notice to proceed: only after the contract is signed and its funds are obligated. */
    public function issueNoticeToProceed(User $hope, Contract $contract, string $effectiveOn): Contract
    {
        ContractGuard::require($hope, 'award.approve', $contract->agency_id);
        if ($contract->status !== ContractStatus::Signed) {
            throw new WorkflowViolation('The contract must be signed first.');
        }
        if (! BudgetObligation::where('contract_id', $contract->id)->whereNull('contract_amendment_id')->where('status', 'active')->exists()) {
            throw new WorkflowViolation('Funds must be obligated (ORS/BURS) before the notice to proceed.');
        }

        return DB::transaction(function () use ($hope, $contract, $effectiveOn) {
            ($this->transition)($contract, ContractStatus::Ongoing, $hope);
            $contract->forceFill(['notice_to_proceed_at' => now(), 'effective_on' => $effectiveOn])->save();
            ($this->transition)($contract->contractAward->procurementProject, ProcurementProjectStatus::Implementation, $hope, "NTP for {$contract->reference_no}");

            return $contract;
        });
    }

    public function ratePerformance(User $actor, Contract $contract, string $rating, ?string $remarks = null, ?string $periodStart = null, ?string $periodEnd = null): SupplierPerformance
    {
        ContractGuard::require($actor, 'contract.manage', $contract->agency_id);
        if (! is_numeric($rating) || (float) $rating < 1 || (float) $rating > 5) {
            throw new WorkflowViolation('Rate performance from 1 to 5.');
        }

        return SupplierPerformance::create([
            'supplier_id' => $contract->supplier_id, 'contract_id' => $contract->id, 'evaluated_by' => $actor->id,
            'period_start' => $periodStart, 'period_end' => $periodEnd ?? Carbon::today()->toDateString(), 'rating' => $rating, 'remarks' => $remarks,
        ]);
    }
}
