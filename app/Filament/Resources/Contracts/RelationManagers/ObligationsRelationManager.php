<?php

namespace App\Filament\Resources\Contracts\RelationManagers;

use App\Domain\Shared\Money;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ObligationsRelationManager extends RelationManager
{
    protected static string $relationship = 'obligations';

    protected static ?string $title = 'Obligations';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['budgetAllocation', 'obligatedBy']))
            ->columns([
                TextColumn::make('obligated_at')->dateTime(),
                TextColumn::make('ors_burs_reference')->label('ORS/BURS'),
                TextColumn::make('budgetAllocation.reference_no')->label('Allotment'),
                TextColumn::make('amount')->formatStateUsing(fn ($state) => Money::format((string) $state)),
                TextColumn::make('status')->badge(),
                TextColumn::make('obligatedBy.name')->label('By'),
            ]);
    }
}
