<?php

namespace App\Filament\Resources\Contracts\RelationManagers;

use App\Domain\Contracts\ContractAmendments;
use App\Domain\Contracts\ContractObligations;
use App\Domain\Shared\Money;
use App\Enums\ContractStatus;
use App\Filament\Concerns\ReportsDomainViolations;
use App\Models\BudgetAllocation;
use App\Models\Contract;
use App\Models\ContractAmendment;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class AmendmentsRelationManager extends RelationManager
{
    use ReportsDomainViolations;

    protected static string $relationship = 'amendments';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        /** @var Contract $contract */
        $contract = $this->getOwnerRecord();
        $user = fn () => Filament::auth()->user();

        return $table
            ->columns([
                TextColumn::make('amendment_no')->label('No.'),
                TextColumn::make('amendment_type')->label('Type')->formatStateUsing(fn (string $state) => ContractAmendments::TYPES[$state] ?? $state),
                TextColumn::make('description')->wrap(),
                TextColumn::make('amount_change')->label('Amount')->formatStateUsing(fn ($state) => Money::format((string) $state)),
                TextColumn::make('days_extension')->label('Days')->placeholder('—'),
                TextColumn::make('status')->badge(),
            ])
            ->headerActions([
                Action::make('propose')
                    ->label('Propose amendment')
                    ->visible(fn () => ($user()?->hasPermission('contract.manage') ?? false) && in_array($contract->status, [ContractStatus::Signed, ContractStatus::Ongoing], true))
                    ->schema([
                        Select::make('type')->options(ContractAmendments::TYPES)->required()->live(),
                        Textarea::make('description')->required(),
                        TextInput::make('days')->label('Days of extension')->integer()->minValue(1)
                            ->visible(fn (Get $get) => $get('type') === 'extension')->required(fn (Get $get) => $get('type') === 'extension'),
                        TextInput::make('amount')->label('Additional amount (₱)')->numeric()->gt(0)
                            ->visible(fn (Get $get) => $get('type') === 'variation_order')->required(fn (Get $get) => $get('type') === 'variation_order'),
                        TextInput::make('legal_basis')->maxLength(255),
                    ])
                    ->action(fn (array $data, Action $action) => static::guarded($action, fn () => app(ContractAmendments::class)->propose(
                        $user(), $contract, $data['type'], $data['description'], (string) ($data['amount'] ?? '0'), (int) ($data['days'] ?? 0), $data['legal_basis'] ?? null), 'Amendment proposed')),
            ])
            ->recordActions([
                Action::make('approve')
                    ->color('success')
                    ->visible(fn (ContractAmendment $r) => $r->status === 'proposed' && ($user()?->hasPermission('award.approve') ?? false))
                    ->requiresConfirmation()
                    ->action(fn (ContractAmendment $r, Action $action) => static::guarded($action, fn () => app(ContractAmendments::class)->approve($user(), $r), 'Amendment approved')),
                Action::make('reject')
                    ->color('danger')
                    ->visible(fn (ContractAmendment $r) => $r->status === 'proposed' && ($user()?->hasPermission('award.approve') ?? false))
                    ->schema([Textarea::make('reason')->required()])
                    ->action(fn (ContractAmendment $r, array $data, Action $action) => static::guarded($action, fn () => app(ContractAmendments::class)->reject($user(), $r, $data['reason']), 'Amendment rejected')),
                Action::make('obligate')
                    ->label('Obligate variation')
                    ->visible(fn (ContractAmendment $r) => $r->status === 'approved' && ($user()?->hasPermission('budget.obligate') ?? false))
                    ->schema([
                        Select::make('allocation_id')->label('Allotment')->required()
                            ->options(BudgetAllocation::where('agency_id', $contract->agency_id)->where('status', 'approved')->pluck('reference_no', 'id')),
                        TextInput::make('ors')->label('ORS/BURS reference')->required(),
                    ])
                    ->action(fn (ContractAmendment $r, array $data, Action $action) => static::guarded($action, fn () => app(ContractObligations::class)->obligateAmendment(
                        $user(), $r, BudgetAllocation::findOrFail($data['allocation_id']), $data['ors'], (string) Str::uuid()), 'Variation obligated and applied')),
            ]);
    }
}
