<?php

namespace App\Domain\Contracts;

use App\Domain\Regulatory\RuleBook;
use App\Domain\Shared\Money;
use App\Domain\Shared\WorkflowViolation;
use App\Enums\ContractStatus;
use App\Models\AuditLog;
use App\Models\Contract;
use App\Models\ContractAmendment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Contract amendments (L-09; docs/16 "Unauthorized amendment → deny"): proposed by contract staff,
 * approved only by the HoPE.
 *
 * - Time extensions apply on approval.
 * - Additive variation orders must stay within the cumulative ceiling of the approved
 *   CONTRACT-VARIATION rule ({"max_cumulative_percent": "10"} for example) and apply only after the
 *   budget officer obligates the additional amount.
 * - Deductive variations are not supported yet: they need a de-obligation procedure agreed with
 *   accounting.
 */
class ContractAmendments
{
    public const VARIATION_RULE = 'CONTRACT-VARIATION';

    public const TYPES = ['extension' => 'Time extension', 'variation_order' => 'Variation order (additive)'];

    public function __construct(private RuleBook $rules) {}

    public function propose(User $actor, Contract $contract, string $type, string $description, string $amountChange = '0', int $daysExtension = 0, ?string $legalBasis = null): ContractAmendment
    {
        ContractGuard::require($actor, 'contract.manage', $contract->agency_id);
        if (! in_array($contract->status, [ContractStatus::Signed, ContractStatus::Ongoing], true)) {
            throw new WorkflowViolation('Only signed or ongoing contracts can be amended.');
        }
        if (! array_key_exists($type, self::TYPES) || blank($description)) {
            throw new WorkflowViolation('Choose the amendment type and describe it.');
        }
        $cents = Money::toCents($amountChange);
        if ($type === 'extension' && ($cents !== 0 || $daysExtension <= 0)) {
            throw new WorkflowViolation('A time extension adds days and does not change the amount.');
        }
        if ($type === 'variation_order' && $cents <= 0) {
            throw new WorkflowViolation('Variation orders here are additive; deductive variations are not supported yet.');
        }

        return DB::transaction(function () use ($actor, $contract, $type, $description, $cents, $daysExtension, $legalBasis) {
            Contract::whereKey($contract->id)->lockForUpdate()->first();

            return ContractAmendment::create([
                'contract_id' => $contract->id,
                'amendment_no' => (int) ContractAmendment::where('contract_id', $contract->id)->max('amendment_no') + 1,
                'amendment_type' => $type,
                'description' => $description,
                'amount_change' => Money::fromCents($cents),
                'days_extension' => $daysExtension ?: null,
                'legal_basis' => $legalBasis,
                'status' => 'proposed',
                'proposed_by' => $actor->id,
            ]);
        });
    }

    public function approve(User $hope, ContractAmendment $amendment): ContractAmendment
    {
        $contract = $amendment->contract;
        ContractGuard::require($hope, 'award.approve', $contract->agency_id);
        if ($hope->id === $amendment->proposed_by) {
            throw new WorkflowViolation('The proposer of an amendment cannot approve it.');
        }

        return DB::transaction(function () use ($hope, $amendment, $contract) {
            $locked = ContractAmendment::whereKey($amendment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'proposed') {
                throw new WorkflowViolation("The amendment is {$locked->status}.");
            }
            if ($locked->amendment_type === 'variation_order') {
                $this->assertWithinCeiling($contract, $locked);
            }

            $locked->forceFill(['status' => 'approved', 'approved_by' => $hope->id, 'approved_at' => now()])->save();
            AuditLog::record('contract.amendment_approved', $locked, null, ['type' => $locked->amendment_type, 'amount_change' => $locked->amount_change]);

            return $locked->amendment_type === 'extension' ? $this->apply($locked) : $locked;
        });
    }

    public function reject(User $hope, ContractAmendment $amendment, string $reason): ContractAmendment
    {
        ContractGuard::require($hope, 'award.approve', $amendment->contract->agency_id);
        if ($amendment->status !== 'proposed' || blank($reason)) {
            throw new WorkflowViolation('Only a proposed amendment can be rejected, with a reason.');
        }
        $amendment->forceFill(['status' => 'rejected'])->save();
        AuditLog::record('contract.amendment_rejected', $amendment, null, null, ['reason' => $reason]);

        return $amendment;
    }

    /** Applies an approved amendment to the contract terms. */
    public function apply(ContractAmendment $amendment): ContractAmendment
    {
        $contract = Contract::whereKey($amendment->contract_id)->lockForUpdate()->firstOrFail();
        $newAmount = Money::toCents((string) $contract->contract_amount) + Money::toCents((string) $amendment->amount_change);
        $contract->forceFill([
            'contract_amount' => Money::fromCents($newAmount),
            'end_on' => $amendment->days_extension && $contract->end_on ? $contract->end_on->copy()->addDays($amendment->days_extension) : $contract->end_on,
        ])->save();
        $amendment->forceFill(['status' => 'applied', 'applied_at' => now()])->save();
        AuditLog::record('contract.amendment_applied', $amendment, null, ['contract_amount' => $contract->contract_amount, 'end_on' => $contract->end_on?->toDateString()]);

        return $amendment;
    }

    private function assertWithinCeiling(Contract $contract, ContractAmendment $amendment): void
    {
        $rule = $this->rules->effective(self::VARIATION_RULE, $contract->contractAward->procurementProject->created_at);
        $max = $rule?->conditions['max_cumulative_percent'] ?? null;
        if ($max === null) {
            throw new WorkflowViolation('No approved '.self::VARIATION_RULE.' rule with max_cumulative_percent is in effect; variation orders cannot be approved.');
        }
        $original = (string) $contract->contractAward->awarded_amount;
        $cumulative = (string) (ContractAmendment::where('contract_id', $contract->id)->where('amendment_type', 'variation_order')
            ->whereIn('status', ['approved', 'applied'])->sum('amount_change') ?: '0');
        $total = Money::fromCents(Money::toCents($cumulative) + Money::toCents((string) $amendment->amount_change));
        if (! ContractGuard::gte($original, (string) $max, $total, '100')) {
            throw new WorkflowViolation("Cumulative variations would exceed {$max}% of the original contract price.");
        }
    }
}
