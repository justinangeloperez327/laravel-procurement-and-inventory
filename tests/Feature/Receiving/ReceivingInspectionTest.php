<?php

use App\Domain\Contracts\PurchaseOrders;
use App\Domain\Identity\DelegatePermission;
use App\Domain\Identity\IdentityViolation;
use App\Domain\Receiving\Deliveries;
use App\Domain\Receiving\DeliveryQuantities;
use App\Domain\Receiving\Discrepancies;
use App\Domain\Receiving\Inspections;
use App\Domain\Shared\WorkflowViolation;
use App\Enums\DeliveryStatus;
use App\Enums\InspectionResult;
use App\Enums\PurchaseOrderStatus;
use App\Models\DeliveryDiscrepancy;
use App\Models\Item;
use App\Models\Permission;
use App\Models\StatusHistory;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->c = receivingContext();
    $this->inspections = app(Inspections::class);
    $this->inspect = fn ($delivery, string $accepted, string $rejected = '0', ?string $reason = null) => $this->inspections->inspect(
        $this->c->inspector, $delivery, [$delivery->items()->sole()->id => ['accepted' => $accepted, 'rejected' => $rejected, 'reason' => $reason]],
    );
});

it('receives a delivery against an acknowledged PO and queues it for inspection', function () {
    $delivery = deliver($this->c, '40');

    expect($delivery->status)->toBe(DeliveryStatus::InspectionPending)
        ->and($delivery->received_by)->toBe($this->c->receiver->id)
        ->and(StatusHistory::where('subject_type', $delivery->getMorphClass())->where('subject_id', $delivery->id)->pluck('to_status')->all())->toBe(['received', 'inspection_pending'])
        ->and(DeliveryQuantities::remaining($this->c->poLine))->toBe(600000)
        ->and(fn () => deliver($this->c, '1'))->toThrow(QueryException::class); // same supplier DR number
});

it('requires an acknowledged purchase order and delivery.receive', function () {
    app(PurchaseOrders::class)->cancel($this->c->officer, $this->c->po, 'Test');
    expect(fn () => deliver($this->c, '1'))->toThrow(WorkflowViolation::class, 'acknowledged');

    expect(fn () => app(Deliveries::class)->record($this->c->inspector, $this->c->po, $this->c->warehouse, 'DR-9', [$this->c->poLine->id => ['quantity' => '1']]))
        ->toThrow(WorkflowViolation::class, 'delivery.receive');
});

it('flags over-delivery and never lets the excess be accepted (docs/15 phase 9)', function () {
    $delivery = deliver($this->c, '110');

    $flag = DeliveryDiscrepancy::where('discrepancy_type', 'overdelivery')->sole();
    expect($flag->quantity)->toBe('10.0000')
        ->and(fn () => ($this->inspect)($delivery, '110'))->toThrow(WorkflowViolation::class, 'reject the excess');

    $inspection = ($this->inspect)($delivery, '100', '10', 'Excess over the purchase order');
    expect($inspection->result)->toBe(InspectionResult::PartiallyAccepted);
});

it('flags late deliveries for liquidated damages review', function () {
    deliver($this->c, '10', at: now()->addWeeks(3)->toDateTimeString());

    expect(DeliveryDiscrepancy::where('discrepancy_type', 'late')->sole()->description)->toContain('liquidated damages');
});

it('never lets a receiving officer gain inspection authority', function () {
    expect(fn () => grant($this->c->receiver, 'inspection_officer'))->toThrow(IdentityViolation::class, 'incompatible')
        ->and(fn () => app(DelegatePermission::class)($this->c->inspector, $this->c->receiver,
            Permission::where('code', 'inspection.accept')->sole(), CarbonImmutable::now(), CarbonImmutable::now()->addDay(), 'Leave'))
        ->toThrow(IdentityViolation::class, 'incompatible');
});

it('refuses an inspector who received the delivery (defence in depth)', function () {
    $delivery = deliver($this->c, '10');
    DB::table('deliveries')->where('id', $delivery->id)->update(['received_by' => $this->c->inspector->id]);

    ($this->inspect)($delivery->fresh(), '10');
})->throws(WorkflowViolation::class, 'received the delivery');

it('posts only the accepted quantity after a partially failed inspection (docs/16)', function () {
    $delivery = deliver($this->c, '100');
    $inspection = ($this->inspect)($delivery, '70', '30', 'Wet and torn reams');

    expect($delivery->fresh()->status)->toBe(DeliveryStatus::PartiallyAccepted)
        ->and(DeliveryDiscrepancy::where('discrepancy_type', 'rejected')->sole()->quantity)->toBe('30.0000')
        ->and(DeliveryQuantities::postable()->count())->toBe(0); // not yet accepted into custody

    expect(fn () => $this->inspections->accept($this->c->inspector, $inspection))->toThrow(WorkflowViolation::class, 'stock.accept');
    $iar = $this->inspections->accept($this->c->supply, $inspection);

    expect($iar->reference_no)->toStartWith('IAR-')
        ->and(DeliveryQuantities::postable()->sole()->quantity_accepted)->toBe('70.0000')
        ->and($this->c->po->fresh()->status)->toBe(PurchaseOrderStatus::PartiallyDelivered)
        ->and(fn () => $this->inspections->accept($this->c->supply, $inspection))->toThrow(WorkflowViolation::class, 'already issued');

    // The replacement delivery completes the order.
    $replacement = deliver($this->c, '30', 'DR-002');
    $this->inspections->accept($this->c->supply, ($this->inspect)($replacement, '30'));
    expect($this->c->po->fresh()->status)->toBe(PurchaseOrderStatus::Delivered)
        ->and(DeliveryQuantities::postable()->count())->toBe(2);
});

it('moves fully rejected deliveries to discrepancy follow-up and never accepts them', function () {
    $delivery = deliver($this->c, '20');
    $inspection = ($this->inspect)($delivery, '0', '20', 'Wrong paper size');

    expect($delivery->fresh()->status)->toBe(DeliveryStatus::DiscrepancyFollowup)
        ->and(fn () => $this->inspections->accept($this->c->supply, $inspection))->toThrow(WorkflowViolation::class, 'accepted quantities');
});

it('requires results to account for every delivered unit, with reasons for rejection', function () {
    $delivery = deliver($this->c, '20');

    expect(fn () => ($this->inspect)($delivery, '15', '4'))->toThrow(WorkflowViolation::class, 'add up')
        ->and(fn () => ($this->inspect)($delivery, '15', '5'))->toThrow(WorkflowViolation::class, 'reason');
});

it('freezes deliveries, inspections and IARs', function () {
    $delivery = deliver($this->c, '10');
    $inspection = ($this->inspect)($delivery, '10');
    $iar = $this->inspections->accept($this->c->supply, $inspection);

    expect(fn () => $delivery->items()->sole()->update(['quantity_delivered' => 99]))->toThrow(LogicException::class)
        ->and(fn () => $inspection->items()->sole()->update(['quantity_accepted' => 99]))->toThrow(LogicException::class)
        ->and(fn () => $inspection->fresh()->update(['remarks' => 'x']))->toThrow(LogicException::class)
        ->and(fn () => $iar->update(['reference_no' => 'X']))->toThrow(LogicException::class)
        ->and(fn () => ($this->inspect)($delivery->fresh(), '10'))->toThrow(WorkflowViolation::class, 'not awaiting inspection');
});

it('enforces lot, expiry and serial tracking', function () {
    Item::whereKey($this->c->paper->id)->update(['is_lot_tracked' => true, 'tracks_expiry' => true]);
    expect(fn () => deliver($this->c, '5'))->toThrow(WorkflowViolation::class, 'lot number')
        ->and(fn () => deliver($this->c, '5', extra: ['lot_number' => 'L1', 'expiry_date' => now()->subDay()->toDateString()]))->toThrow(WorkflowViolation::class, 'expired');

    Item::whereKey($this->c->paper->id)->update(['is_lot_tracked' => false, 'tracks_expiry' => false, 'is_serialized' => true]);
    expect(fn () => deliver($this->c, '2', extra: ['serial_numbers' => ['A1']]))->toThrow(WorkflowViolation::class, 'one serial number per unit');
    deliver($this->c, '2', 'DR-S1', ['serial_numbers' => ['A1', 'A2']]);
    expect(fn () => deliver($this->c, '1', 'DR-S2', ['serial_numbers' => ['A2']]))->toThrow(WorkflowViolation::class, 'already received');
});

it('resolves discrepancies with a record', function () {
    deliver($this->c, '10', at: now()->addWeeks(3)->toDateTimeString());
    $late = DeliveryDiscrepancy::sole();

    app(Discrepancies::class)->resolve($this->c->officer, $late, 'Liquidated damages of ₱120 to be deducted from payment');
    expect($late->fresh()->status)->toBe('resolved')->and($late->fresh()->resolved_by)->toBe($this->c->officer->id);
});
