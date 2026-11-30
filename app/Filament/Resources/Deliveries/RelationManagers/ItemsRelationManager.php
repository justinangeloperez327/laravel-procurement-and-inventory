<?php

namespace App\Filament\Resources\Deliveries\RelationManagers;

use App\Domain\Shared\Quantity;
use App\Models\DeliveryItem;
use App\Models\InspectionItem;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Delivered lines';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $result = fn (DeliveryItem $r) => InspectionItem::where('delivery_item_id', $r->id)->whereHas('inspection', fn ($q) => $q->where('status', 'completed'))->latest('id')->first();

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('purchaseOrderItem.unitOfMeasure'))
            ->columns([
                TextColumn::make('purchaseOrderItem.description')->label('Item')->wrap(),
                TextColumn::make('quantity_delivered')->label('Delivered')->formatStateUsing(fn ($state) => Quantity::format((string) $state)),
                TextColumn::make('purchaseOrderItem.unitOfMeasure.code')->label('Unit'),
                TextColumn::make('accepted')->label('Accepted')->state(fn (DeliveryItem $r) => ($i = $result($r)) ? Quantity::format((string) $i->quantity_accepted) : '—'),
                TextColumn::make('rejected')->label('Rejected')->state(fn (DeliveryItem $r) => ($i = $result($r)) ? Quantity::format((string) $i->quantity_rejected) : '—'),
                TextColumn::make('lot_number')->placeholder('—'),
                TextColumn::make('expiry_date')->date()->placeholder('—'),
                TextColumn::make('serial_numbers')->label('Serials')->state(fn (DeliveryItem $r) => $r->serial_numbers ? implode(', ', $r->serial_numbers) : '—')->wrap(),
            ]);
    }
}
