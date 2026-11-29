<?php

namespace App\Filament\Resources\Contracts\RelationManagers;

use App\Domain\Contracts\PurchaseOrders;
use App\Domain\Shared\Money;
use App\Enums\ContractStatus;
use App\Enums\PurchaseOrderStatus;
use App\Filament\Concerns\ReportsDomainViolations;
use App\Models\Contract;
use App\Models\PurchaseOrder;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PurchaseOrdersRelationManager extends RelationManager
{
    use ReportsDomainViolations;

    protected static string $relationship = 'purchaseOrders';

    protected static ?string $title = 'Purchase orders';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        /** @var Contract $contract */
        $contract = $this->getOwnerRecord();
        $canManage = fn () => Filament::auth()->user()?->hasPermission('contract.manage') ?? false;

        return $table
            ->columns([
                TextColumn::make('reference_no')->label('PO no.'),
                TextColumn::make('issued_on')->date(),
                TextColumn::make('delivery_due_on')->date(),
                TextColumn::make('delivery_place'),
                TextColumn::make('total_amount')->label('Total')->formatStateUsing(fn ($state) => Money::format((string) $state)),
                TextColumn::make('status')->badge()->formatStateUsing(fn (PurchaseOrderStatus $state) => $state->label()),
            ])
            ->headerActions([
                Action::make('issuePo')
                    ->label('Issue purchase order')
                    ->visible(fn () => $canManage() && $contract->status === ContractStatus::Ongoing)
                    ->schema(fn () => [
                        DatePicker::make('delivery_due_on')->required(),
                        TextInput::make('delivery_place')->required()->maxLength(255),
                        ...$contract->items()->get()->map(fn ($item) => TextInput::make("quantities.{$item->id}")
                            ->label("Quantity — {$item->description} (contracted {$item->quantity})")->numeric()->minValue(0)
                            ->helperText('Leave empty to order everything remaining.'))->all(),
                    ])
                    ->action(function (array $data, Action $action) use ($contract) {
                        $quantities = array_filter($data['quantities'] ?? [], fn ($q) => filled($q));
                        static::guarded($action, fn () => app(PurchaseOrders::class)->issue(Filament::auth()->user(), $contract, $data['delivery_due_on'],
                            $data['delivery_place'], $quantities === [] ? null : array_map('strval', $quantities)), 'Purchase order issued');
                    }),
            ])
            ->recordActions([
                Action::make('acknowledge')
                    ->visible(fn (PurchaseOrder $r) => $canManage() && $r->status === PurchaseOrderStatus::Issued)
                    ->action(fn (PurchaseOrder $r, Action $action) => static::guarded($action, fn () => app(PurchaseOrders::class)->acknowledge(Filament::auth()->user(), $r), 'Acknowledgement recorded')),
                Action::make('cancel')
                    ->color('danger')
                    ->visible(fn (PurchaseOrder $r) => $canManage() && in_array($r->status, [PurchaseOrderStatus::Issued, PurchaseOrderStatus::Acknowledged], true))
                    ->schema([Textarea::make('reason')->required()])
                    ->action(fn (PurchaseOrder $r, array $data, Action $action) => static::guarded($action, fn () => app(PurchaseOrders::class)->cancel(Filament::auth()->user(), $r, $data['reason']), 'Purchase order cancelled')),
            ]);
    }
}
