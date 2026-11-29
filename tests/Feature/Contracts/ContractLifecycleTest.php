<?php

use App\Domain\Bidding\Disputes;
use App\Domain\Budget\BudgetLedger;
use App\Domain\Contracts\Awards;
use App\Domain\Contracts\ContractAmendments;
use App\Domain\Contracts\ContractObligations;
use App\Domain\Contracts\Contracts;
use App\Domain\Contracts\PurchaseOrders;
use App\Domain\Shared\Money;
use App\Domain\Shared\WorkflowViolation;
use App\Domain\Suppliers\SupplierSanctions;
use App\Enums\ContractStatus;
use App\Enums\ProcurementProjectStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SanctionType;
use App\Models\BudgetObligation;
use App\Models\ContractSecurity;

beforeEach(function () {
    $this->c = contractContext();
    $this->awards = app(Awards::class);
    $this->contracts = app(Contracts::class);
    $this->obligations = app(ContractObligations::class);
    $this->available = fn () => Money::fromCents(app(BudgetLedger::class)->balance($this->c->allocation->fresh())->available());
    $this->ongoing = function () {
        $contract = draftedContract($this->c);
        $this->contracts->sign($this->c->hope, $contract, now()->toDateString());
        $this->obligations->obligate($this->c->budget, $contract->fresh(), 'ORS-2027-01-0001', 'k1');
        $this->contracts->issueNoticeToProceed($this->c->hope, $contract->fresh(), now()->toDateString());

        return $contract->fresh();
    };
});

it('prepares the award from the post-qualified offer and lets only the HoPE approve it', function () {
    $award = $this->awards->prepare($this->c->officer, $this->c->project);

    expect($award->awarded_amount)->toBe('24000.00')->and($award->supplier_id)->toBe($this->c->suppliers[0]->id)
        ->and(fn () => $this->awards->approve($this->c->chair, $award))->toThrow(WorkflowViolation::class, 'award.approve');

    $this->awards->approve($this->c->hope, $award);
    expect($award->fresh()->status)->toBe('approved')->and($this->c->project->fresh()->status)->toBe(ProcurementProjectStatus::Awarded);
});

it('stops award while a protest is pending (docs/16)', function () {
    $disputes = app(Disputes::class);
    $mr = $disputes->fileReconsideration($this->c->officer, $this->c->project, $this->c->suppliers[0], 'x');
    $award = $this->awards->prepare($this->c->officer, $this->c->project);

    expect(fn () => $this->awards->approve($this->c->hope, $award))->toThrow(WorkflowViolation::class, 'reconsideration is pending');

    $disputes->decideReconsideration($this->c->chair, $mr, false, 'Denied');
    $protest = $disputes->fileProtest($this->c->officer, $this->c->project, $this->c->suppliers[0], 'Unfair');
    expect(fn () => $this->awards->approve($this->c->hope, $award))->toThrow(WorkflowViolation::class, 'protest is pending');

    $disputes->decideProtest($this->c->hope, $protest, false, 'Denied');
    expect($this->awards->approve($this->c->hope, $award)->status)->toBe('approved');
});

it('refuses award to a supplier sanctioned after recommendation', function () {
    $award = $this->awards->prepare($this->c->officer, $this->c->project);
    app(SupplierSanctions::class)->record($this->c->hope, $this->c->suppliers[0], SanctionType::Suspension, 'GPPB', 'R-1', 'x', now()->toDateString());

    $this->awards->approve($this->c->hope, $award);
})->throws(WorkflowViolation::class, 'not eligible');

it('fails the procurement when the HoPE disapproves', function () {
    $award = $this->awards->prepare($this->c->officer, $this->c->project);
    $this->awards->disapprove($this->c->hope, $award, 'Price not advantageous');

    expect($this->c->project->fresh()->status)->toBe(ProcurementProjectStatus::Failed);
});

it('drafts the contract with lines adding up to the awarded amount', function () {
    $contract = draftedContract($this->c);

    expect($contract->reference_no)->toStartWith('CON-')
        ->and($contract->contract_amount)->toBe('24000.00')
        ->and((string) $contract->items()->sum('total'))->toBe('24000.00');
});

it('blocks signing without a sufficient, accepted performance security (docs/16)', function () {
    $contract = draftedContract($this->c, '1100.00'); // below 5% of 24,000

    expect(fn () => $this->contracts->sign($this->c->hope, $contract, now()->toDateString()))->toThrow(WorkflowViolation::class, 'minimum percentage');

    $bond = $this->contracts->recordSecurity($this->c->officer, $contract, 'performance', 'surety_bond', '7200.00', now()->toDateString(), now()->addMonths(4)->toDateString());
    expect(fn () => $this->contracts->sign($this->c->hope, $contract, now()->toDateString()))->toThrow(WorkflowViolation::class);
    expect(fn () => $this->contracts->acceptSecurity($this->c->officer, $bond))->toThrow(WorkflowViolation::class, 'recorded a security');

    $this->contracts->acceptSecurity($this->c->contracts, $bond);
    $this->contracts->sign($this->c->hope, $contract, now()->toDateString());
    expect($contract->fresh()->status)->toBe(ContractStatus::Signed)->and($this->c->project->fresh()->status)->toBe(ProcurementProjectStatus::Contracted);
});

it('requires the security to cover the contract period', function () {
    $contract = draftedContract($this->c);
    $short = app(Contracts::class)->recordSecurity($this->c->officer, $contract, 'performance', 'cash', '5000.00', now()->toDateString(), now()->addMonth()->toDateString());
    ContractSecurity::where('contract_id', $contract->id)->where('id', '!=', $short->id)->update(['status' => 'released']);
    $this->contracts->acceptSecurity($this->c->contracts, $short);

    $this->contracts->sign($this->c->hope, $contract, now()->toDateString());
})->throws(WorkflowViolation::class, 'remain valid');

it('freezes contract terms once signed', function () {
    $contract = draftedContract($this->c);
    $this->contracts->sign($this->c->hope, $contract, now()->toDateString());

    expect(fn () => $contract->fresh()->update(['title' => 'Changed']))->toThrow(LogicException::class)
        ->and(fn () => $contract->items()->first()->update(['unit_price' => 1]))->toThrow(LogicException::class);
});

it('converts the reservation into an obligation and returns savings to the allotment', function () {
    expect(($this->available)())->toBe('975000.00'); // ₱25,000 reserved

    $contract = draftedContract($this->c);
    $this->contracts->sign($this->c->hope, $contract, now()->toDateString());
    expect(fn () => $this->contracts->issueNoticeToProceed($this->c->hope, $contract->fresh(), now()->toDateString()))->toThrow(WorkflowViolation::class, 'obligated');

    $obligations = $this->obligations->obligate($this->c->budget, $contract->fresh(), 'ORS-2027-01-0001', 'key-1');
    expect($obligations)->toHaveCount(1)
        ->and($obligations[0]->amount)->toBe('24000.00')
        ->and($obligations[0]->budgetReservation->status)->toBe('converted')
        ->and(($this->available)())->toBe('976000.00')
        ->and($this->obligations->obligate($this->c->budget, $contract->fresh(), 'ORS-2027-01-0001', 'key-1'))->toHaveCount(1)
        ->and(BudgetObligation::count())->toBe(1);

    $this->contracts->issueNoticeToProceed($this->c->hope, $contract->fresh(), now()->toDateString());
    expect($contract->fresh()->status)->toBe(ContractStatus::Ongoing)->and($this->c->project->fresh()->status)->toBe(ProcurementProjectStatus::Implementation);
});

it('issues purchase orders within the contracted quantities', function () {
    $contract = ($this->ongoing)();
    $item = $contract->items()->sole();
    $pos = app(PurchaseOrders::class);

    $first = $pos->issue($this->c->officer, $contract, now()->addWeeks(2)->toDateString(), 'Supply office', [$item->id => '40']);
    expect($first->status)->toBe(PurchaseOrderStatus::Issued)->and($first->total_amount)->toBe('9600.00')
        ->and(fn () => $pos->issue($this->c->officer, $contract, now()->addWeeks(3)->toDateString(), 'Supply office', [$item->id => '61']))->toThrow(WorkflowViolation::class, 'remain');

    $second = $pos->issue($this->c->officer, $contract, now()->addWeeks(3)->toDateString(), 'Supply office');
    expect($second->items()->sole()->quantity)->toBe('60.0000')
        ->and(PurchaseOrders::orderedTotal($contract))->toBe('24000.00')
        ->and(fn () => $pos->issue($this->c->officer, $contract, now()->toDateString(), 'x'))->toThrow(WorkflowViolation::class, 'Nothing remains');

    $pos->acknowledge($this->c->officer, $first);
    expect($first->fresh()->status)->toBe(PurchaseOrderStatus::Acknowledged);
});

it('denies unauthorized amendments and caps variation orders (docs/16)', function () {
    $contract = ($this->ongoing)();
    $amendments = app(ContractAmendments::class);

    $extension = $amendments->propose($this->c->officer, $contract, 'extension', 'Typhoon delay', '0', 15, 'Force majeure clause');
    expect(fn () => $amendments->approve($this->c->chair, $extension))->toThrow(WorkflowViolation::class, 'award.approve');
    $amendments->approve($this->c->hope, $extension);
    expect($extension->fresh()->status)->toBe('applied')->and($contract->fresh()->end_on->toDateString())->toBe(now()->addMonths(3)->addDays(15)->toDateString());

    $tooMuch = $amendments->propose($this->c->officer, $contract->fresh(), 'variation_order', 'Additional reams', '2400.01');
    expect(fn () => $amendments->approve($this->c->hope, $tooMuch))->toThrow(WorkflowViolation::class, 'exceed 10%');

    $vo = $amendments->propose($this->c->officer, $contract->fresh(), 'variation_order', 'Additional reams', '2400.00');
    $amendments->approve($this->c->hope, $vo);
    expect($vo->fresh()->status)->toBe('approved')->and($contract->fresh()->contract_amount)->toBe('24000.00');

    $this->obligations->obligateAmendment($this->c->budget, $vo->fresh(), $this->c->allocation, 'ORS-2027-01-0002', 'vo-1');
    expect($vo->fresh()->status)->toBe('applied')->and($contract->fresh()->contract_amount)->toBe('26400.00')
        ->and(fn () => $vo->fresh()->update(['amount_change' => '1.00']))->toThrow(LogicException::class);
});

it('rates supplier performance', function () {
    $contract = ($this->ongoing)();

    expect($this->contracts->ratePerformance($this->c->officer, $contract, '4.5', 'On-time partial delivery')->rating)->toBe('4.5000')
        ->and(fn () => $this->contracts->ratePerformance($this->c->officer, $contract, '6'))->toThrow(WorkflowViolation::class);
});
