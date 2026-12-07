<?php

namespace App\Filament\Widgets;

use App\Models\Budget;
use App\Models\User;
use App\Services\Budgets\BudgetProgressService;
use App\Services\Family\FamilyAccessService;
use Carbon\Carbon;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;

class BudgetsProgressOverview extends Widget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 6;

    protected string $view = 'filament.widgets.budgets-progress-overview';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        $userId = auth()->id();

        if (! $userId) {
            return false;
        }

        return app(FamilyAccessService::class)
            ->accessibleBudgetsQuery($userId)
            ->where('is_active', true)
            ->exists();
    }

    /**
     * @return array{
     *     items: Collection<int, array{
     *         budget: Budget,
     *         spent: float,
     *         limit: float,
     *         remaining: float,
     *         percentage: float,
     *         bar_percentage: float,
     *         status: string
     *     }>
     * }
     */
    protected function getViewData(): array
    {
        $userId = auth()->id();

        if (! $userId) {
            return ['items' => collect()];
        }

        $filters = $this->filters ?? [];
        $authUser = auth()->user();
        $timezone = $authUser instanceof User ? $authUser->preferredTimezone() : User::DEFAULT_TIMEZONE;

        $periodStart = filled($filters['date_from'] ?? null)
            ? Carbon::parse((string) $filters['date_from'], $timezone)->startOfDay()->utc()
            : now($timezone)->startOfMonth()->utc();

        $periodEnd = filled($filters['date_to'] ?? null)
            ? Carbon::parse((string) $filters['date_to'], $timezone)->endOfDay()->utc()
            : $periodStart->copy()->timezone($timezone)->endOfMonth()->utc();

        $accountId = filled($filters['account_id'] ?? null) ? (int) $filters['account_id'] : null;
        $categoryId = filled($filters['category_id'] ?? null) ? (int) $filters['category_id'] : null;
        $scope = in_array($filters['scope'] ?? null, ['all', 'mine', 'family'], true)
            ? (string) $filters['scope']
            : 'all';

        return [
            'items' => app(BudgetProgressService::class)->progressForUser(
                (int) $userId,
                $periodStart,
                $periodEnd,
                $accountId,
                $categoryId,
                $scope,
            ),
        ];
    }
}
