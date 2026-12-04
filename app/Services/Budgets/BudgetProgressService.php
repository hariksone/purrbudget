<?php

namespace App\Services\Budgets;

use App\Models\Budget;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class BudgetProgressService
{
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
    ): Collection {
        $userId = $user instanceof User ? (int) $user->getKey() : $user;
        $start = ($periodStart ?? now()->startOfMonth())->copy()->startOfDay();
        $end = ($periodEnd ?? $start->copy()->endOfMonth())->copy()->endOfDay();
        $targetMonth = $start->format('Y-m');

        $budgets = Budget::query()
            ->where('user_id', $userId)
            ->where('is_active', true)
            ->where(function (Builder $query) use ($targetMonth): void {
                $query->whereNull('month')
                    ->orWhere('month', $targetMonth);
            })
            ->when(
                $categoryId !== null,
                fn (Builder $query): Builder => $query->where('category_id', $categoryId),
            )
            ->with('category')
            ->get();

        if ($budgets->isEmpty()) {
            return collect();
        }

        // Prefer a month-specific budget over a recurring default for the same category + currency.
        $effectiveBudgets = $budgets
            ->sortByDesc(fn (Budget $budget): int => $budget->month === $targetMonth ? 1 : 0)
            ->unique(fn (Budget $budget): string => $budget->category_id.':'.strtoupper((string) $budget->currency))
            ->values();

        $categoryIds = $effectiveBudgets->pluck('category_id')->unique()->values()->all();

        $spentRows = Transaction::query()
            ->leftJoin('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->where('transactions.user_id', $userId)
            ->where('transactions.type', 'expense')
            ->whereIn('transactions.category_id', $categoryIds)
            ->whereBetween('transactions.happened_at', [$start, $end])
            ->when(
                $accountId !== null,
                fn (Builder $query): Builder => $query->where('transactions.account_id', $accountId),
            )
            ->selectRaw("transactions.category_id, COALESCE(accounts.currency, 'UAH') as currency, SUM(transactions.amount) as total_spent")
            ->groupBy('transactions.category_id', 'accounts.currency')
            ->get();

        /** @var array<string, float> $spentByKey */
        $spentByKey = [];

        foreach ($spentRows as $row) {
            $key = $row->category_id.':'.strtoupper((string) $row->currency);
            $spentByKey[$key] = round((float) $row->total_spent, 2);
        }

        return $effectiveBudgets
            ->map(function (Budget $budget) use ($spentByKey): array {
                $currency = strtoupper((string) $budget->currency) ?: 'UAH';
                $key = $budget->category_id.':'.$currency;
                $spent = $spentByKey[$key] ?? 0.0;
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
}
