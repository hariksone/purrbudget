<?php

namespace App\Filament\Widgets;

use App\Models\Account;
use App\Services\Family\FamilyAccessService;
use App\Services\Monobank\MonobankSyncService;
use Filament\Notifications\Notification;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Throwable;

class AccountsBalanceOverview extends Widget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 3;

    protected string $view = 'filament.widgets.accounts-balance-overview';

    protected int|string|array $columnSpan = 'full';

    public function syncMonobankAccount(int $accountId): void
    {
        $account = Account::query()
            ->whereKey($accountId)
            ->where('user_id', auth()->id())
            ->where('sync_source', 'monobank')
            ->first();

        if ($account === null) {
            return;
        }

        try {
            $importedCount = app(MonobankSyncService::class)->syncAccount($account, userId: auth()->id());

            Notification::make()
                ->title(__('budget.accounts.sync_success_title'))
                ->body(__('budget.accounts.sync_success_body', [
                    'account' => $account->name,
                    'count' => $importedCount,
                ]))
                ->success()
                ->send();
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->title(__('budget.accounts.sync_error_title'))
                ->body(__('budget.accounts.sync_error_body'))
                ->danger()
                ->send();
        }
    }

    /**
     * @return array{accounts: Collection<int, Account>}
     */
    protected function getViewData(): array
    {
        $scope = $this->filters['scope'] ?? 'all';
        $normalizedScope = in_array($scope, ['all', 'mine', 'family'], true) ? $scope : 'all';

        $accounts = app(FamilyAccessService::class)
            ->accessibleAccountsQuery(auth()->id(), $normalizedScope)
            ->with('user')
            ->when(
                filled($this->filters['account_id'] ?? null),
                fn (Builder $query): Builder => $query->whereKey($this->filters['account_id']),
            )
            ->orderBy('is_archived')
            ->orderBy('name')
            ->get();

        return [
            'accounts' => $accounts,
        ];
    }
}
