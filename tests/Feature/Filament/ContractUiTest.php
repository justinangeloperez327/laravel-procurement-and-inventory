<?php

use App\Enums\ContractStatus;
use App\Filament\Resources\Contracts\Pages\ViewContract;
use App\Filament\Resources\Contracts\RelationManagers\PurchaseOrdersRelationManager;
use App\Filament\Resources\Contracts\RelationManagers\SecuritiesRelationManager;
use App\Filament\Resources\ProcurementProjects\Pages\ViewProcurementProject;
use App\Models\Contract;
use App\Models\ContractAward;
use App\Models\PurchaseOrder;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function () {
    $this->c = contractContext();
});

it('takes the award from preparation to a drafted contract on the project page', function () {
    $view = fn () => Livewire::test(ViewProcurementProject::class, ['record' => $this->c->project->id]);

    $this->actingAs($this->c->officer);
    $view()->callAction('prepareAward')->assertNotified('Award prepared for HoPE approval');

    $this->actingAs($this->c->hope);
    $view()->callAction('approveAward')->assertNotified('Award approved');

    $this->actingAs($this->c->officer);
    $view()->callAction('issueNoa')->assertNotified('Notice of award issued');
    $view()->callAction('recordAcceptance', ['accepted_at' => now()->toDateTimeString()])->assertNotified('Acceptance recorded');
    $view()->callAction('draftContract', ['title' => 'Supply of paper', 'end_on' => now()->addMonths(3)->toDateString()])->assertNotified('Contract drafted');

    expect(ContractAward::sole()->status)->toBe('accepted')->and(Contract::sole()->status)->toBe(ContractStatus::Draft);
    $this->get('/admin/contracts/'.Contract::sole()->id)->assertOk()->assertSee('₱24,000.00');
});

it('records and accepts securities, signs, obligates, issues NTP and a PO on the contract page', function () {
    $contract = draftedContract($this->c, '500.00'); // too small
    $this->actingAs($this->c->hope);
    Livewire::test(ViewContract::class, ['record' => $contract->id])
        ->callAction('sign', ['signed_on' => now()->toDateString()])
        ->assertNotified('Change not allowed');

    $this->actingAs($this->c->officer);
    $securities = fn () => Livewire::test(SecuritiesRelationManager::class, ['ownerRecord' => $contract->fresh(), 'pageClass' => ViewContract::class]);
    $securities()->callAction(TestAction::make('recordSecurity')->table(), [
        'type' => 'performance', 'form' => 'cash', 'amount' => '1500', 'valid_from' => now()->toDateString(), 'valid_until' => now()->addMonths(5)->toDateString(),
    ])->assertNotified('Security recorded');
    $this->actingAs($this->c->contracts);
    $securities()->callAction(TestAction::make('accept')->table($contract->securities()->where('amount', '1500.00')->sole()))->assertNotified('Security accepted');

    $this->actingAs($this->c->hope);
    Livewire::test(ViewContract::class, ['record' => $contract->id])->callAction('sign', ['signed_on' => now()->toDateString()])->assertNotified('Contract signed');
    $this->actingAs($this->c->budget);
    Livewire::test(ViewContract::class, ['record' => $contract->id])->callAction('obligate', ['ors' => 'ORS-2027-0009'])->assertNotified('Funds obligated');
    $this->actingAs($this->c->hope);
    Livewire::test(ViewContract::class, ['record' => $contract->id])->callAction('noticeToProceed', ['effective_on' => now()->toDateString()])->assertNotified('Notice to proceed issued');

    $this->actingAs($this->c->officer);
    Livewire::test(PurchaseOrdersRelationManager::class, ['ownerRecord' => $contract->fresh(), 'pageClass' => ViewContract::class])
        ->callAction(TestAction::make('issuePo')->table(), ['delivery_due_on' => now()->addWeeks(2)->toDateString(), 'delivery_place' => 'Supply office'])
        ->assertNotified('Purchase order issued');

    expect($contract->fresh()->status)->toBe(ContractStatus::Ongoing)->and(PurchaseOrder::sole()->total_amount)->toBe('24000.00');
    $this->get('/admin/purchase-orders')->assertOk()->assertSee(PurchaseOrder::sole()->reference_no);
});
