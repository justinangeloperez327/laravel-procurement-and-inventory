<?php

namespace App\Filament\Resources\Contracts;

use App\Domain\Contracts\ContractObligations;
use App\Domain\Contracts\Contracts;
use App\Domain\Contracts\PurchaseOrders;
use App\Domain\Shared\Money;
use App\Enums\ContractStatus;
use App\Filament\Concerns\ReportsDomainViolations;
use App\Filament\Concerns\ScopedToUserAgency;
use App\Filament\Resources\Contracts\Pages\ListContracts;
use App\Filament\Resources\Contracts\Pages\ViewContract;
use App\Filament\Resources\Contracts\RelationManagers\AmendmentsRelationManager;
use App\Filament\Resources\Contracts\RelationManagers\ItemsRelationManager;
use App\Filament\Resources\Contracts\RelationManagers\ObligationsRelationManager;
use App\Filament\Resources\Contracts\RelationManagers\PurchaseOrdersRelationManager;
use App\Filament\Resources\Contracts\RelationManagers\SecuritiesRelationManager;
use App\Models\BudgetObligation;
use App\Models\Contract;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use UnitEnum;

class ContractResource extends Resource
{
    use ReportsDomainViolations, ScopedToUserAgency;

    protected static ?string $model = Contract::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Procurement';

    protected static ?int $navigationSort = 30;

    protected static ?string $recordTitleAttribute = 'reference_no';

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(3)->columnSpanFull()->schema([
                TextEntry::make('reference_no')->label('Reference'),
                TextEntry::make('status')->badge()->formatStateUsing(fn (ContractStatus $state) => $state->label())
                    ->color(fn (ContractStatus $state) => static::statusColor($state)),
                TextEntry::make('contract_amount')->label('Contract amount')->formatStateUsing(fn ($state) => Money::format((string) $state)),
                TextEntry::make('title')->columnSpan(2),
                TextEntry::make('supplier.name')->label('Supplier'),
                TextEntry::make('contractAward.procurementProject.reference_no')->label('Procurement project'),
                TextEntry::make('contractAward.noa_reference')->label('Notice of award'),
                TextEntry::make('signed_on')->date()->placeholder('Not signed'),
                TextEntry::make('notice_to_proceed_at')->label('Notice to proceed')->dateTime()->placeholder('—'),
                TextEntry::make('effective_on')->date()->placeholder('—'),
                TextEntry::make('end_on')->date()->placeholder('—'),
                TextEntry::make('obligated')->label('Obligated')
                    ->state(fn (Contract $record) => Money::format((string) BudgetObligation::where('contract_id', $record->id)->where('status', 'active')->sum('amount'))),
                TextEntry::make('ordered')->label('Ordered (POs)')->state(fn (Contract $record) => Money::format(PurchaseOrders::orderedTotal($record))),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('supplier'))
            ->columns([
                TextColumn::make('reference_no')->label('Reference')->searchable()->sortable(),
                TextColumn::make('title')->searchable()->wrap(),
                TextColumn::make('supplier.name')->label('Supplier'),
                TextColumn::make('contract_amount')->label('Amount')->formatStateUsing(fn ($state) => Money::format((string) $state)),
                TextColumn::make('status')->badge()->formatStateUsing(fn (ContractStatus $state) => $state->label())
                    ->color(fn (ContractStatus $state) => static::statusColor($state)),
                TextColumn::make('end_on')->date()->sortable(),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([ViewAction::make()]);
    }

    public static function statusColor(ContractStatus $status): string
    {
        return match ($status) {
            ContractStatus::Draft => 'warning',
            ContractStatus::Signed => 'info',
            ContractStatus::Ongoing => 'success',
            ContractStatus::Completed => 'gray',
            ContractStatus::Terminated, ContractStatus::Cancelled => 'danger',
        };
    }

    /** @return list<Action> */
    public static function headerActions(): array
    {
        $user = fn (): ?User => Filament::auth()->user();

        return [
            Action::make('sign')
                ->label('Sign contract')
                ->icon('heroicon-o-pencil')->color('success')
                ->visible(fn (Contract $record) => $record->status === ContractStatus::Draft && ($user()?->hasPermission('award.approve') ?? false))
                ->schema([DatePicker::make('signed_on')->required()->default(now())])
                ->modalDescription('Requires lines that add up to the contract amount and an accepted performance security meeting the approved rule.')
                ->action(function (Contract $record, array $data, Action $action) use ($user) {
                    static::guarded($action, fn () => app(Contracts::class)->sign($user(), $record, $data['signed_on']), 'Contract signed');
                    $record->refresh();
                }),
            Action::make('obligate')
                ->label('Obligate funds')
                ->icon('heroicon-o-banknotes')
                ->visible(fn (Contract $record) => $record->status === ContractStatus::Signed && ($user()?->hasPermission('budget.obligate') ?? false)
                    && ! BudgetObligation::where('contract_id', $record->id)->whereNull('contract_amendment_id')->where('status', 'active')->exists())
                ->schema([TextInput::make('ors')->label('ORS/BURS reference')->required()->maxLength(64)])
                ->modalDescription(fn (Contract $record) => 'Converts the purchase request reservations into obligations of '.Money::format((string) $record->contract_amount).'.')
                ->action(fn (Contract $record, array $data, Action $action) => static::guarded($action,
                    fn () => app(ContractObligations::class)->obligate($user(), $record, $data['ors'], (string) Str::uuid()), 'Funds obligated')),
            Action::make('noticeToProceed')
                ->label('Issue notice to proceed')
                ->icon('heroicon-o-play')->color('success')
                ->visible(fn (Contract $record) => $record->status === ContractStatus::Signed && ($user()?->hasPermission('award.approve') ?? false))
                ->schema([DatePicker::make('effective_on')->required()->default(now())])
                ->action(function (Contract $record, array $data, Action $action) use ($user) {
                    static::guarded($action, fn () => app(Contracts::class)->issueNoticeToProceed($user(), $record, $data['effective_on']), 'Notice to proceed issued');
                    $record->refresh();
                }),
            Action::make('ratePerformance')
                ->label('Rate supplier')
                ->icon('heroicon-o-star')
                ->visible(fn (Contract $record) => $record->status === ContractStatus::Ongoing && ($user()?->hasPermission('contract.manage') ?? false))
                ->schema([TextInput::make('rating')->numeric()->minValue(1)->maxValue(5)->required(), Textarea::make('remarks')])
                ->action(fn (Contract $record, array $data, Action $action) => static::guarded($action,
                    fn () => app(Contracts::class)->ratePerformance($user(), $record, (string) $data['rating'], $data['remarks'] ?? null), 'Rating recorded')),
        ];
    }

    public static function getRelations(): array
    {
        return [
            ItemsRelationManager::class,
            SecuritiesRelationManager::class,
            PurchaseOrdersRelationManager::class,
            AmendmentsRelationManager::class,
            ObligationsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListContracts::route('/'),
            'view' => ViewContract::route('/{record}'),
        ];
    }
}
