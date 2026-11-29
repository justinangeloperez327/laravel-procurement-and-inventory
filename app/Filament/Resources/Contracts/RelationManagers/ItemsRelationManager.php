<?php

namespace App\Filament\Resources\Contracts\RelationManagers;

use App\Domain\Shared\Money;
use App\Models\Contract;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Contract lines. While drafting, unit prices can be adjusted so the lines equal the contract amount. */
class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Lines';

    public function isReadOnly(): bool
    {
        /** @var Contract $contract */
        $contract = $this->getOwnerRecord();

        return ! (auth()->user()?->can('update', $contract) ?? false);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('unit_price')->label('Unit price (₱)')->numeric()->required()->minValue(0),
            DatePicker::make('delivery_due_on'),
        ]);
    }

    public function table(Table $table): Table
    {
        /** @var Contract $contract */
        $contract = $this->getOwnerRecord();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('unitOfMeasure'))
            ->description(fn () => 'Lines total '.Money::format((string) $contract->items()->sum('total')).' of '.Money::format((string) $contract->contract_amount).'.')
            ->columns([
                TextColumn::make('description')->wrap(),
                TextColumn::make('quantity')->numeric(),
                TextColumn::make('unitOfMeasure.code')->label('Unit'),
                TextColumn::make('unit_price')->formatStateUsing(fn ($state) => Money::formatUnitCost($state)),
                TextColumn::make('total')->formatStateUsing(fn ($state) => Money::format((string) $state)),
                TextColumn::make('delivery_due_on')->date()->placeholder('—'),
            ])
            ->recordActions([EditAction::make()]);
    }
}
