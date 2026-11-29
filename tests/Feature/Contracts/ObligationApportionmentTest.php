<?php

use App\Domain\Budget\BudgetLedger;
use App\Domain\Contracts\ContractObligations;
use App\Domain\Procurement\CreateProcurementProject;
use App\Domain\Shared\Money;
use App\Enums\ContractStatus;
use App\Enums\ProcurementCategory;
use App\Models\BudgetReservation;
use App\Models\Contract;
use App\Models\ContractAward;
use App\Models\PurchaseRequestItem;

it('apportions the contract over requests exactly and keeps unprocured lines funded', function () {
    $c = procurementContext();
    // PR 1 has two lines (₱10,000 and ₱3,000); PR 2 has one line (₱20,000).
    $pr1 = approvedRequest($c, '40', '250.00');
    $pr1Second = PurchaseRequestItem::factory()->make(['unit_of_measure_id' => $c->uom->id, 'quantity' => 12, 'estimated_unit_cost' => '250.00']);
    // Add the second PR 1 line while bypassing the freeze, as if it were part of the original request.
    PurchaseRequestItem::withoutEvents(fn () => $pr1->items()->create($pr1Second->only(['description', 'unit_of_measure_id', 'quantity', 'estimated_unit_cost'])));
    $pr2 = approvedRequest($c, '80', '250.00');

    // The project covers PR 1's first line and PR 2: ABC ₱30,000. The contract is ₱27,000.
    $project = app(CreateProcurementProject::class)($c->officer, $c->fy, 'Paper', ProcurementCategory::Goods,
        [$pr1->items()->orderBy('id')->value('id'), $pr2->items()->value('id')]);
    $award = ContractAward::factory()->create(['procurement_project_id' => $project->id, 'awarded_amount' => '27000.00', 'status' => 'accepted']);
    $contract = Contract::factory()->create(['agency_id' => $c->agency->id, 'contract_award_id' => $award->id, 'contract_amount' => '27000.00', 'status' => ContractStatus::Signed]);

    $before = app(BudgetLedger::class)->balance($c->allocation->fresh())->available();
    $obligations = app(ContractObligations::class)->obligate($c->budget, $contract, 'ORS-1', 'split');

    // PR 1: 27,000 × 10,000 / 30,000 = 9,000; PR 2 takes the remainder, 18,000.
    expect(array_map(fn ($o) => $o->amount, $obligations))->toBe(['9000.00', '18000.00']);

    // PR 1's unprocured ₱3,000 line keeps a new active reservation.
    $newReservation = BudgetReservation::where('purchase_request_id', $pr1->id)->where('status', 'active')->sole();
    expect($newReservation->amount)->toBe('3000.00');

    // Net change: reservations of ₱10,000 (PR 1, certified before its second line) and ₱20,000 become obligations of ₱27,000 plus a ₱3,000 reservation.
    $after = app(BudgetLedger::class)->balance($c->allocation->fresh())->available();
    expect(Money::fromCents($after - $before))->toBe('0.00');
});
