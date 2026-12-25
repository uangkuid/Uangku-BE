<?php

namespace App\Filament\Resources\WalletDeletionRequests;

use App\Enums\WalletDeletionRequestStatus;
use App\Exceptions\FamilyRotationException;
use App\Exceptions\GeneralException;
use App\Filament\Resources\WalletDeletionRequests\Pages\ListWalletDeletionRequests;
use App\Models\AuditLog;
use App\Models\WalletDeletionRequest;
use App\Services\WalletDeletionRequest\WalletDeletionRequestService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Wallet deletion requests waiting for a decision, metadata only (zero-knowledge). Seeing them is
 * `ViewAny:WalletDeletionRequest`; deciding needs `Delete:Wallet`.
 */
class WalletDeletionRequestResource extends Resource
{
    protected static ?string $model = WalletDeletionRequest::class;

    protected static string|\BackedEnum|null $navigationIcon = 'fluentui-delete-24-o';

    protected static string|\BackedEnum|null $activeNavigationIcon = 'fluentui-delete-24';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('staffsus/navigation.groups.operations');
    }

    public static function getModelLabel(): string
    {
        return __('staffsus/wallet_deletion_requests.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('staffsus/wallet_deletion_requests.plural_label');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    private static function canDecide(): bool
    {
        return (bool) Filament::auth()->user()?->can('Delete:Wallet');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at')
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with('targetWallet')
                ->addSelect(['last_frozen_at' => AuditLog::select('created_at')
                    // target_id is text and wallet a uuid, which PostgreSQL does not compare uncast.
                    ->whereRaw('target_id = CAST(wallet_deletion_requests.wallet AS CHAR(36))')
                    ->where('action', 'wallet.freeze')
                    ->latest()
                    ->limit(1)]))
            ->columns([
                TextColumn::make('wallet')
                    ->label(__('staffsus/wallets.fields.wallet_id'))
                    ->searchable()
                    ->copyable(),
                TextColumn::make('targetWallet.type')
                    ->label(__('staffsus/wallets.fields.type'))
                    ->badge(),
                TextColumn::make('targetWallet.families')
                    ->label(__('staffsus/wallets.fields.family_id'))
                    ->placeholder(__('staffsus/wallets.fields.personal'))
                    ->toggleable(),
                TextColumn::make('requested_by')
                    ->label(__('staffsus/wallet_deletion_requests.fields.requested_by'))
                    ->searchable()
                    ->copyable(),
                TextColumn::make('status')
                    ->label(__('staffsus/wallets.fields.status'))
                    ->badge()
                    ->color('warning')
                    ->formatStateUsing(fn (WalletDeletionRequestStatus $state) => __("staffsus/wallet_deletion_requests.statuses.{$state->value}")),
                TextColumn::make('last_frozen_at')
                    ->label(__('staffsus/wallet_deletion_requests.fields.last_frozen_at'))
                    ->placeholder(__('staffsus/wallet_deletion_requests.fields.never_frozen'))
                    ->dateTime(),
                TextColumn::make('created_at')
                    ->label(__('staffsus/wallet_deletion_requests.fields.requested_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label(__('staffsus/wallet_deletion_requests.actions.approve'))
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(fn () => self::canDecide())
                    ->requiresConfirmation()
                    ->modalDescription(__('staffsus/wallet_deletion_requests.modals.approve_description'))
                    ->action(fn (WalletDeletionRequest $record) => self::decide(
                        fn (WalletDeletionRequestService $service) => $service->approve($record),
                        __('staffsus/wallet_deletion_requests.notifications.approved'),
                    )),
                Action::make('reject')
                    ->label(__('staffsus/wallet_deletion_requests.actions.reject'))
                    ->icon('heroicon-o-x-circle')
                    ->color('gray')
                    ->visible(fn () => self::canDecide())
                    ->requiresConfirmation()
                    ->modalDescription(__('staffsus/wallet_deletion_requests.modals.reject_description'))
                    ->action(fn (WalletDeletionRequest $record) => self::decide(
                        fn (WalletDeletionRequestService $service) => $service->reject($record),
                        __('staffsus/wallet_deletion_requests.notifications.rejected'),
                    )),
            ]);
    }

    /** @param  \Closure(WalletDeletionRequestService): void  $decision */
    private static function decide(\Closure $decision, string $done): void
    {
        try {
            $decision(app(WalletDeletionRequestService::class));
        } catch (GeneralException|FamilyRotationException $e) {
            Notification::make()
                ->title(__('staffsus/wallet_deletion_requests.notifications.failed'))
                ->body($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()->title($done)->success()->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWalletDeletionRequests::route('/'),
        ];
    }
}
