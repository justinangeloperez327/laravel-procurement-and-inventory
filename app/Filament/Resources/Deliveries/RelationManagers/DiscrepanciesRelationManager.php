<?php

namespace App\Filament\Resources\Deliveries\RelationManagers;

use App\Domain\Receiving\Discrepancies;
use App\Domain\Shared\Quantity;
use App\Filament\Concerns\ReportsDomainViolations;
use App\Models\Delivery;
use App\Models\DeliveryDiscrepancy;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class DiscrepanciesRelationManager extends RelationManager
{
    use ReportsDomainViolations;

    protected static string $relationship = 'discrepancies';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        /** @var Delivery $delivery */
        $delivery = $this->getOwnerRecord();
        $user = fn () => Filament::auth()->user();
        $canRaise = fn () => ($user()?->hasPermission('delivery.receive') ?? false) || ($user()?->hasPermission('inspection.accept') ?? false);

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['raisedBy', 'resolvedBy']))
            ->columns([
                TextColumn::make('discrepancy_type')->label('Type')->badge()->formatStateUsing(fn (string $state) => Discrepancies::TYPES[$state] ?? $state),
                TextColumn::make('quantity')->formatStateUsing(fn ($state) => $state === null ? '—' : Quantity::format((string) $state)),
                TextColumn::make('description')->wrap(),
                TextColumn::make('status')->badge()->color(fn (string $state) => $state === 'open' ? 'warning' : 'success'),
                TextColumn::make('resolution')->placeholder('—')->wrap(),
            ])
            ->headerActions([
                Action::make('raise')
                    ->label('Record discrepancy')
                    ->visible($canRaise)
                    ->schema([
                        Select::make('type')->options(Discrepancies::TYPES)->required(),
                        TextInput::make('quantity')->numeric()->minValue(0),
                        Textarea::make('description')->required(),
                    ])
                    ->action(fn (array $data, Action $action) => static::guarded($action, fn () => app(Discrepancies::class)->raise(
                        $user(), $delivery, $data['type'], $data['description'], filled($data['quantity'] ?? null) ? (string) $data['quantity'] : null), 'Discrepancy recorded')),
            ])
            ->recordActions([
                Action::make('resolve')
                    ->visible(fn (DeliveryDiscrepancy $r) => $r->status === 'open' && ($canRaise() || ($user()?->hasPermission('contract.manage') ?? false)))
                    ->schema([Textarea::make('resolution')->required()])
                    ->action(fn (DeliveryDiscrepancy $r, array $data, Action $action) => static::guarded($action,
                        fn () => app(Discrepancies::class)->resolve($user(), $r, $data['resolution']), 'Discrepancy resolved')),
            ]);
    }
}
