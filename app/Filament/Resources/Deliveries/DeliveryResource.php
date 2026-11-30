<?php

namespace App\Filament\Resources\Deliveries;

use App\Domain\Receiving\Deliveries;
use App\Domain\Receiving\DeliveryQuantities;
use App\Domain\Receiving\Inspections;
use App\Domain\Shared\Quantity;
use App\Enums\DeliveryStatus;
use App\Enums\InspectionResult;
use App\Enums\PurchaseOrderStatus;
use App\Filament\Concerns\ReportsDomainViolations;
use App\Filament\Concerns\ScopedToUserAgency;
use App\Filament\Resources\Deliveries\Pages\ListDeliveries;
use App\Filament\Resources\Deliveries\Pages\ViewDelivery;
use App\Filament\Resources\Deliveries\RelationManagers\DiscrepanciesRelationManager;
use App\Filament\Resources\Deliveries\RelationManagers\ItemsRelationManager;
use App\Models\Delivery;
use App\Models\Inspection;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\Warehouse;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class DeliveryResource extends Resource
{
    use ReportsDomainViolations, ScopedToUserAgency;

    protected static ?string $model = Delivery::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static string|UnitEnum|null $navigationGroup = 'Receiving';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'reference_no';

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(3)->columnSpanFull()->schema([
                TextEntry::make('reference_no')->label('Delivery receipt'),
                TextEntry::make('status')->badge()->formatStateUsing(fn (DeliveryStatus $state) => $state->label())
                    ->color(fn (DeliveryStatus $state) => static::statusColor($state)),
                TextEntry::make('supplier.name')->label('Supplier'),
                TextEntry::make('purchaseOrder.reference_no')->label('Purchase order'),
                TextEntry::make('warehouse.name')->label('Warehouse'),
                TextEntry::make('delivered_at')->dateTime(),
                TextEntry::make('receivedBy.name')->label('Received by'),
                TextEntry::make('inspection')->label('Inspection')
                    ->state(fn (Delivery $record) => ($i = static::inspection($record)) ? "{$i->result?->label()} — {$i->inspectedBy->name}, {$i->inspected_at}" : null)
                    ->placeholder('Awaiting inspection'),
                TextEntry::make('iar')->label('IAR')
                    ->state(fn (Delivery $record) => ($r = static::inspection($record)?->acceptanceReport) ? "{$r->reference_no} — accepted by {$r->acceptedBy->name}" : null)
                    ->placeholder('—'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['supplier', 'purchaseOrder']))
            ->columns([
                TextColumn::make('reference_no')->label('DR no.')->searchable(),
                TextColumn::make('supplier.name')->label('Supplier')->searchable(),
                TextColumn::make('purchaseOrder.reference_no')->label('PO'),
                TextColumn::make('delivered_at')->dateTime()->sortable(),
                TextColumn::make('status')->badge()->formatStateUsing(fn (DeliveryStatus $state) => $state->label())
                    ->color(fn (DeliveryStatus $state) => static::statusColor($state)),
            ])
            ->filters([SelectFilter::make('status')->options(collect(DeliveryStatus::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()]))])
            ->defaultSort('delivered_at', 'desc')
            ->recordActions([ViewAction::make()]);
    }

    public static function statusColor(DeliveryStatus $status): string
    {
        return match ($status) {
            DeliveryStatus::InspectionPending, DeliveryStatus::Received, DeliveryStatus::Scheduled => 'warning',
            DeliveryStatus::Accepted, DeliveryStatus::Posted => 'success',
            DeliveryStatus::PartiallyAccepted => 'info',
            DeliveryStatus::Rejected, DeliveryStatus::DiscrepancyFollowup => 'danger',
        };
    }

    public static function inspection(Delivery $delivery): ?Inspection
    {
        return $delivery->inspections()->with(['inspectedBy', 'acceptanceReport.acceptedBy'])->where('status', 'completed')->latest('id')->first();
    }

    public static function receiveAction(): Action
    {
        $user = fn (): ?User => Filament::auth()->user();

        return Action::make('receive')
            ->label('Receive delivery')
            ->icon('heroicon-o-inbox-arrow-down')
            ->authorize(fn () => $user()?->can('create', Delivery::class) ?? false)
            ->schema([
                Select::make('purchase_order_id')->label('Purchase order')->required()->live()->searchable()
                    ->options(fn () => PurchaseOrder::with('supplier')->where('agency_id', $user()->agency_id)
                        ->whereIn('status', [PurchaseOrderStatus::Acknowledged, PurchaseOrderStatus::PartiallyDelivered])->get()
                        ->mapWithKeys(fn (PurchaseOrder $po) => [$po->id => "{$po->reference_no} — {$po->supplier->name}"])),
                Select::make('warehouse_id')->label('Receiving warehouse')->required()
                    ->options(fn () => Warehouse::where('agency_id', $user()->agency_id)->where('is_active', true)->pluck('name', 'id')),
                TextInput::make('dr')->label("Supplier's delivery receipt no.")->required()->maxLength(64),
                DateTimePicker::make('delivered_at')->required()->default(now()),
                Section::make('Delivered quantities')->schema(fn (Get $get) => PurchaseOrder::find($get('purchase_order_id'))?->items()->with('item')->get()
                    ->map(fn ($line) => Fieldset::make($line->description.' (remaining '.Quantity::format(Quantity::fromUnits(max(DeliveryQuantities::remaining($line), 0))).')')
                        ->schema(array_values(array_filter([
                            TextInput::make("lines.{$line->id}.quantity")->label('Quantity')->numeric()->minValue(0),
                            $line->item?->is_lot_tracked ? TextInput::make("lines.{$line->id}.lot_number")->label('Lot no.') : null,
                            $line->item?->tracks_expiry ? DatePicker::make("lines.{$line->id}.expiry_date")->label('Expiry') : null,
                            $line->item?->is_serialized ? TagsInput::make("lines.{$line->id}.serial_numbers")->label('Serial numbers') : null,
                        ]))))->all() ?? []),
            ])
            ->action(function (array $data, Action $action, $livewire) use ($user) {
                $delivery = null;
                static::guarded($action, function () use ($data, $user, &$delivery) {
                    $delivery = app(Deliveries::class)->record($user(), PurchaseOrder::findOrFail($data['purchase_order_id']),
                        Warehouse::findOrFail($data['warehouse_id']), $data['dr'], $data['lines'] ?? [], $data['delivered_at']);
                }, 'Delivery received');
                $livewire->redirect(static::getUrl('view', ['record' => $delivery]));
            });
    }

    /** @return list<Action> */
    public static function headerActions(): array
    {
        $user = fn (): ?User => Filament::auth()->user();

        return [
            Action::make('inspect')
                ->label('Record inspection')
                ->icon('heroicon-o-clipboard-document-check')
                ->visible(fn (Delivery $record) => $record->status === DeliveryStatus::InspectionPending && ($user()?->hasPermission('inspection.accept') ?? false)
                    && $user()->id !== $record->received_by)
                ->schema(fn (Delivery $record) => [
                    ...$record->items()->with('purchaseOrderItem')->get()->map(fn ($line) => Fieldset::make($line->purchaseOrderItem->description.' — delivered '.Quantity::format((string) $line->quantity_delivered))
                        ->schema([
                            TextInput::make("results.{$line->id}.accepted")->label('Accepted')->numeric()->minValue(0)->required()->default(Quantity::format((string) $line->quantity_delivered)),
                            TextInput::make("results.{$line->id}.rejected")->label('Rejected')->numeric()->minValue(0)->default('0'),
                            TextInput::make("results.{$line->id}.reason")->label('Reason for rejection'),
                        ])->columns(3))->all(),
                    Textarea::make('remarks'),
                ])
                ->action(function (Delivery $record, array $data, Action $action) use ($user) {
                    static::guarded($action, fn () => app(Inspections::class)->inspect($user(), $record, $data['results'] ?? [], $data['remarks'] ?? null), 'Inspection recorded');
                    $record->refresh();
                }),
            Action::make('accept')
                ->label('Accept into custody (IAR)')
                ->icon('heroicon-o-check-badge')->color('success')
                ->visible(fn (Delivery $record) => ($i = static::inspection($record)) && $i->result !== InspectionResult::Rejected && $i->acceptanceReport === null
                    && ($user()?->hasPermission('stock.accept') ?? false) && $user()->id !== $i->inspected_by)
                ->requiresConfirmation()
                ->modalDescription('Issues the Inspection and Acceptance Report for the accepted quantities. Only these quantities can be posted to stock.')
                ->action(fn (Delivery $record, Action $action) => static::guarded($action, fn () => app(Inspections::class)->accept($user(), static::inspection($record)), 'IAR issued')),
        ];
    }

    public static function getRelations(): array
    {
        return [ItemsRelationManager::class, DiscrepanciesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDeliveries::route('/'),
            'view' => ViewDelivery::route('/{record}'),
        ];
    }
}
