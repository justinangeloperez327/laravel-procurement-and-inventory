<?php

use App\Enums\DeliveryStatus;
use App\Filament\Resources\Deliveries\Pages\ListDeliveries;
use App\Filament\Resources\Deliveries\Pages\ViewDelivery;
use App\Models\AcceptanceReport;
use App\Models\Delivery;
use Livewire\Livewire;

beforeEach(function () {
    $this->c = receivingContext();
});

it('receives, inspects and accepts a delivery on the screens', function () {
    $this->actingAs($this->c->receiver);
    Livewire::test(ListDeliveries::class)
        ->callAction('receive', [
            'purchase_order_id' => $this->c->po->id, 'warehouse_id' => $this->c->warehouse->id, 'dr' => 'DR-7781',
            'delivered_at' => now()->toDateTimeString(), 'lines' => [$this->c->poLine->id => ['quantity' => '100']],
        ])
        ->assertNotified('Delivery received');
    $delivery = Delivery::sole();
    $line = $delivery->items()->sole();

    Livewire::test(ViewDelivery::class, ['record' => $delivery->id])->assertActionHidden('inspect');

    $this->actingAs($this->c->inspector);
    Livewire::test(ViewDelivery::class, ['record' => $delivery->id])
        ->callAction('inspect', ['results' => [$line->id => ['accepted' => '95', 'rejected' => '5', 'reason' => 'Torn wrappers']]])
        ->assertNotified('Inspection recorded')
        ->assertActionHidden('accept');

    $this->actingAs($this->c->supply);
    Livewire::test(ViewDelivery::class, ['record' => $delivery->id])->callAction('accept')->assertNotified('IAR issued');

    expect($delivery->fresh()->status)->toBe(DeliveryStatus::PartiallyAccepted)
        ->and(AcceptanceReport::sole()->accepted_by)->toBe($this->c->supply->id);
    $this->get("/admin/deliveries/{$delivery->id}")->assertOk()->assertSee(AcceptanceReport::sole()->reference_no);
});

it('keeps receiving pages from unrelated users', function () {
    $this->actingAs($this->c->requester)->get('/admin/deliveries')->assertForbidden();
    $this->actingAs($this->c->inspector)->get('/admin/deliveries')->assertOk();
});
