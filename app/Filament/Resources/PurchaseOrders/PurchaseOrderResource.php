<?php

namespace App\Filament\Resources\PurchaseOrders;

use App\Domain\Shared\Money;
use App\Enums\PurchaseOrderStatus;
use App\Filament\Concerns\ScopedToUserAgency;
use App\Filament\Resources\Contracts\ContractResource;
use App\Filament\Resources\PurchaseOrders\Pages\ListPurchaseOrders;
use App\Models\PurchaseOrder;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/** All purchase orders; they are issued and managed from their contract. */
class PurchaseOrderResource extends Resource
{
    use ScopedToUserAgency;

    protected static ?string $model = PurchaseOrder::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static string|UnitEnum|null $navigationGroup = 'Procurement';

    protected static ?int $navigationSort = 40;

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['supplier', 'contract']))
            ->columns([
                TextColumn::make('reference_no')->label('PO no.')->searchable()->sortable(),
                TextColumn::make('supplier.name')->label('Supplier')->searchable(),
                TextColumn::make('contract.reference_no')->label('Contract'),
                TextColumn::make('delivery_due_on')->date()->sortable(),
                TextColumn::make('total_amount')->label('Total')->formatStateUsing(fn ($state) => Money::format((string) $state)),
                TextColumn::make('status')->badge()->formatStateUsing(fn (PurchaseOrderStatus $state) => $state->label()),
            ])
            ->filters([SelectFilter::make('status')->options(collect(PurchaseOrderStatus::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()]))])
            ->defaultSort('id', 'desc')
            ->recordActions([
                Action::make('openContract')->label('Contract')->icon('heroicon-o-arrow-top-right-on-square')
                    ->visible(fn (PurchaseOrder $r) => $r->contract_id !== null)
                    ->url(fn (PurchaseOrder $r) => ContractResource::getUrl('view', ['record' => $r->contract_id])),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListPurchaseOrders::route('/')];
    }
}
