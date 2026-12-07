<?php

namespace App\Services\Budgets;

use App\Models\Budget;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Family\FamilyAccessService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class BudgetProgressService
{
    public function __construct(
        private readonly FamilyAccessService $familyAccessService,
    ) {}

    /**
     * @return Collection<int, array{
     *     budget: Budget,
     *     spent: float,
     *     limit: float,
     *     remaining: float,
     *     percentage: float,
     *     bar_percentage: float,
     *     status: string
     * }>
     */
    public function progressForUser(
        User|int $user,
        ?Carbon $periodStart = null,
        ?Carbon $periodEnd = null,
        ?int $accountId = null,
        ?int $categoryId = null,
        string $scope = 'all',
    ): Collection {
        $userId = $user instanceof User ? (int) $user->getKey() : $user;
        $userModel = $user instanceof User ? $user : User::query()->find($userId);
        $timezone = $userModel?->preferredTimezone() ?? User::DEFAULT_TIMEZONE;

        $start = $periodStart !== null
            ? $periodStart->copy()->utc()
            : now($timezone)->startOfMonth()->utc();

        if ($periodEnd !== null) {
            $end = $periodEnd->copy()->utc();

            if ($end->format('H:i:s') === '00:00:00') {
                $end->endOfDay();
            }
        } else {
            $end = $start->copy()->timezone($timezone)->endOfMonth()->utc();
        }

        $targetMonth = $start->copy()->timezone($timezone)->format('Y-m');

        $budgets = $this->familyAccessService
            ->accessibleBudgetsQuery($userId, $scope)
            ->where('budgets.is_active', true)
            ->where(function (Builder $query) use ($targetMonth): void {
                $query->whereNull('budgets.month')
                    ->orWhere('budgets.month', $targetMonth);
            })
            ->when(
                $categoryId !== null,
                function (Builder $query) use ($userId, $categoryId): Builder {
                    $matchingCategoryIds = $this->familyAccessService->matchingCategoryIds($userId, $categoryId);

                    return $matchingCategoryIds === []
                        ? $query->whereRaw('1 = 0')
                        : $query->whereIn('budgets.category_id', $matchingCategoryIds);
                },
            )
            ->with('category')
            ->get();

        if ($budgets->isEmpty()) {
            return collect();
        }

        // Prefer a month-specific budget over a recurring default for the same scope + category + currency.
        $effectiveBudgets = $budgets
            ->sortByDesc(fn (Budget $budget): int => $budget->month === $targetMonth ? 1 : 0)
            ->unique(fn (Budget $budget): string => ($budget->family_id ?? 'personal').':'.$budget->category_id.':'.strtoupper((string) $budget->currency))
            ->values();

        $personalSpentByKey = $this->aggregatePersonalExpenses($userId, $start, $end, $accountId);
        $familyId = $this->familyAccessService->familyIdFor($userId);
        $familySpent = $familyId !== null
            ? $this->aggregateFamilyExpenses($familyId, $start, $end, $accountId)
            : ['by_category_id' => [], 'by_system_key' => []];

        return $effectiveBudgets
            ->map(function (Budget $budget) use ($personalSpentByKey, $familySpent): array {
                $currency = strtoupper((string) $budget->currency) ?: 'UAH';
                $matchingCategoryIds = $budget->category_id !== null
                    ? $this->familyAccessService->matchingCategoryIds((int) $budget->user_id, (int) $budget->category_id)
                    : [];

                if ($matchingCategoryIds === [] && $budget->category_id !== null) {
                    $matchingCategoryIds = [(int) $budget->category_id];
                }

                $spent = 0.0;

                if ($budget->family_id !== null) {
                    foreach ($matchingCategoryIds as $matchedCategoryId) {
                        $spent = round(
                            $spent + ($familySpent['by_category_id'][$matchedCategoryId.':'.$currency] ?? 0.0),
                            2,
                        );
                    }
                } else {
                    foreach ($matchingCategoryIds as $matchedCategoryId) {
                        $spent = round(
                            $spent + ($personalSpentByKey[$matchedCategoryId.':'.$currency] ?? 0.0),
                            2,
                        );
                    }
                }

                $limit = round((float) $budget->amount, 2);
                $remaining = round($limit - $spent, 2);
                $percentage = $limit > 0 ? round(($spent / $limit) * 100, 1) : 0.0;

                $status = match (true) {
                    $percentage >= 100 => 'exceeded',
                    $percentage >= 80 => 'warning',
                    default => 'ok',
                };

                return [
                    'budget' => $budget,
                    'spent' => $spent,
                    'limit' => $limit,
                    'remaining' => $remaining,
                    'percentage' => $percentage,
                    'bar_percentage' => min(100.0, max(0.0, $percentage)),
                    'status' => $status,
                ];
            })
            ->sortByDesc('percentage')
            ->values();
    }

    /**
     * @return array<string, float>
     */
    private function aggregatePersonalExpenses(int $userId, Carbon $start, Carbon $end, ?int $accountId): array
    {
        $rows = Transaction::query()
            ->leftJoin('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->where('transactions.user_id', $userId)
            ->where('transactions.type', 'expense')
            ->where('transactions.exclude_from_analytics', false)
            ->whereNotNull('transactions.category_id')
            ->whereBetween('transactions.happened_at', [$start, $end])
            ->when(
                $accountId !== null,
                fn (Builder $query): Builder => $query->where('transactions.account_id', $accountId),
            )
            ->selectRaw("transactions.category_id, COALESCE(accounts.currency, 'UAH') as currency, SUM(transactions.amount) as total_spent")
            ->groupBy('transactions.category_id', 'accounts.currency')
            ->get();

        $spentByKey = [];

        foreach ($rows as $row) {
            $key = $row->category_id.':'.strtoupper((string) $row->currency);
            $spentByKey[$key] = round((float) $row->total_spent, 2);
        }

        return $spentByKey;
    }

    /**
     * @return array{by_category_id: array<string, float>, by_system_key: array<string, float>}
     */
    private function aggregateFamilyExpenses(int $familyId, Carbon $start, Carbon $end, ?int $accountId): array
    {
        $rows = Transaction::query()
            ->join('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->leftJoin('categories', 'categories.id', '=', 'transactions.category_id')
            ->where('accounts.family_id', $familyId)
            ->where('transactions.type', 'expense')
            ->where('transactions.exclude_from_analytics', false)
            ->whereNotNull('transactions.category_id')
            ->whereBetween('transactions.happened_at', [$start, $end])
            ->when(
                $accountId !== null,
                fn (Builder $query): Builder => $query->where('transactions.account_id', $accountId),
            )
            ->selectRaw("transactions.category_id, categories.system_key, COALESCE(accounts.currency, 'UAH') as currency, SUM(transactions.amount) as total_spent")
            ->groupBy('transactions.category_id', 'categories.system_key', 'accounts.currency')
            ->get();

        $byCategoryId = [];
        $bySystemKey = [];

        foreach ($rows as $row) {
            $currency = strtoupper((string) $row->currency) ?: 'UAH';
            $amount = round((float) $row->total_spent, 2);

            $categoryKey = $row->category_id.':'.$currency;
            $byCategoryId[$categoryKey] = round(($byCategoryId[$categoryKey] ?? 0.0) + $amount, 2);

            if (filled($row->system_key)) {
                $systemKey = $row->system_key.':'.$currency;
                $bySystemKey[$systemKey] = round(($bySystemKey[$systemKey] ?? 0.0) + $amount, 2);
            }
        }

        return [
            'by_category_id' => $byCategoryId,
            'by_system_key' => $bySystemKey,
        ];
    }
}
