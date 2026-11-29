<?php

namespace App\Filament\Resources\Contracts\RelationManagers;

use App\Domain\Contracts\Contracts;
use App\Domain\Documents\DocumentStore;
use App\Domain\Shared\Money;
use App\Filament\Concerns\ReportsDomainViolations;
use App\Models\Contract;
use App\Models\ContractSecurity;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class SecuritiesRelationManager extends RelationManager
{
    use ReportsDomainViolations;

    protected static string $relationship = 'securities';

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
            ->modifyQueryUsing(fn ($query) => $query->with(['recordedBy', 'acceptedBy']))
            ->columns([
                TextColumn::make('security_type')->label('Type')->formatStateUsing(fn (string $state) => ucfirst($state)),
                TextColumn::make('form')->formatStateUsing(fn (string $state) => Contracts::SECURITY_FORMS[$state] ?? $state),
                TextColumn::make('amount')->formatStateUsing(fn ($state) => Money::format((string) $state)),
                TextColumn::make('valid_until')->date(),
                TextColumn::make('issuer')->placeholder('—'),
                TextColumn::make('status')->badge()->color(fn (string $state) => $state === 'accepted' ? 'success' : 'warning'),
                TextColumn::make('acceptedBy.name')->label('Accepted by')->placeholder('—'),
            ])
            ->headerActions([
                Action::make('recordSecurity')
                    ->label('Record security')
                    ->visible(fn () => $user()?->hasPermission('contract.manage') ?? false)
                    ->schema([
                        Select::make('type')->options(['performance' => 'Performance', 'warranty' => 'Warranty'])->required(),
                        Select::make('form')->options(Contracts::SECURITY_FORMS)->required(),
                        TextInput::make('amount')->label('Amount (₱)')->numeric()->gt(0)->required(),
                        DatePicker::make('valid_from')->required()->default(now()),
                        DatePicker::make('valid_until')->required()->after('valid_from'),
                        TextInput::make('issuer')->maxLength(255),
                        TextInput::make('reference')->label('Reference no.')->maxLength(64),
                        FileUpload::make('file')->label('Scanned security')->storeFiles(false)
                            ->acceptedFileTypes(DocumentStore::ALLOWED_MIME_TYPES)->maxSize(DocumentStore::MAX_BYTES / 1024),
                    ])
                    ->action(fn (array $data, Action $action) => static::guarded($action, fn () => app(Contracts::class)->recordSecurity(
                        $user(), $contract, $data['type'], $data['form'], (string) $data['amount'], $data['valid_from'], $data['valid_until'],
                        $data['issuer'] ?? null, $data['reference'] ?? null, $data['file'] ?? null), 'Security recorded')),
            ])
            ->recordActions([
                Action::make('accept')
                    ->icon('heroicon-o-check-badge')->color('success')
                    ->visible(fn (ContractSecurity $r) => $r->status === 'submitted' && $r->recorded_by !== $user()?->id && ($user()?->hasPermission('contract.manage') ?? false))
                    ->requiresConfirmation()
                    ->modalDescription('Confirm the security was verified with its issuer.')
                    ->action(fn (ContractSecurity $r, Action $action) => static::guarded($action, fn () => app(Contracts::class)->acceptSecurity($user(), $r), 'Security accepted')),
            ]);
    }
}
