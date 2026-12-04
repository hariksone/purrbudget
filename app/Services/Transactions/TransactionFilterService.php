<?php

namespace App\Services\Transactions;

use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class TransactionFilterService
{
    /**
     * @return array{
     *     search: ?string,
     *     type: ?string,
     *     account_id: ?int,
     *     category_id: ?int,
     *     uncategorized: bool,
     *     date_from: ?string,
     *     date_to: ?string
     * }
     */
    public function extractFromRequest(Request $request): array
    {
        $type = $request->string('type')->trim()->toString();

        return [
            'search' => $request->filled('search') ? $request->string('search')->trim()->toString() : null,
            'type' => in_array($type, ['expense', 'income', 'transfer'], true) ? $type : null,
            'account_id' => $request->filled('account_id') && is_numeric($request->input('account_id'))
                ? (int) $request->input('account_id')
                : null,
            'category_id' => $request->filled('category_id') && is_numeric($request->input('category_id'))
                ? (int) $request->input('category_id')
                : null,
            'uncategorized' => $request->boolean('uncategorized'),
            'date_from' => $this->normalizeDate($request->input('date_from')),
            'date_to' => $this->normalizeDate($request->input('date_to')),
        ];
    }

    /**
     * @param  Builder<Transaction>  $query
     * @param  array{
     *     search?: ?string,
     *     type?: ?string,
     *     account_id?: ?int,
     *     category_id?: ?int,
     *     uncategorized?: bool,
     *     date_from?: ?string,
     *     date_to?: ?string
     * }  $filters
     * @return Builder<Transaction>
     */
    public function apply(Builder $query, User|int $user, array $filters): Builder
    {
        $userId = $user instanceof User ? (int) $user->getKey() : $user;

        if (filled($filters['search'] ?? null)) {
            $this->applySearch($query, (string) $filters['search']);
        }

        if (in_array($filters['type'] ?? null, ['expense', 'income', 'transfer'], true)) {
            $query->where('transactions.type', $filters['type']);
        }

        if (filled($filters['account_id'] ?? null)) {
            $accountId = (int) $filters['account_id'];

            $query->where(function (Builder $accountFilterQuery) use ($accountId, $userId): void {
                $accountFilterQuery
                    ->whereHas(
                        'account',
                        fn (Builder $accountQuery): Builder => $accountQuery
                            ->whereKey($accountId)
                            ->where('user_id', $userId),
                    )
                    ->orWhereHas(
                        'transferDestinationAccount',
                        fn (Builder $destinationQuery): Builder => $destinationQuery
                            ->whereKey($accountId)
                            ->where('user_id', $userId),
                    );
            });
        }

        if (filled($filters['category_id'] ?? null)) {
            $categoryId = (int) $filters['category_id'];

            $query->whereHas(
                'category',
                fn (Builder $categoryQuery): Builder => $categoryQuery
                    ->whereKey($categoryId)
                    ->where('user_id', $userId),
            );
        }

        if (! empty($filters['uncategorized'])) {
            $query
                ->whereNull('transactions.category_id')
                ->where('transactions.type', '!=', 'transfer');
        }

        $dateFrom = $this->normalizeDate($filters['date_from'] ?? null);

        if ($dateFrom !== null) {
            $query->whereDate('transactions.happened_at', '>=', $dateFrom);
        }

        $dateTo = $this->normalizeDate($filters['date_to'] ?? null);

        if ($dateTo !== null) {
            $query->whereDate('transactions.happened_at', '<=', $dateTo);
        }

        return $query;
    }

    /**
     * @param  Builder<Transaction>  $query
     * @return Builder<Transaction>
     */
    public function applySearch(Builder $query, string $search): Builder
    {
        $trimmed = trim($search);

        if ($trimmed === '') {
            return $query;
        }

        $patterns = $this->buildLikePatterns($trimmed);
        $matchingSystemKeys = $this->resolveMatchingSystemCategoryKeys($trimmed);

        return $query->where(function (Builder $searchQuery) use ($patterns, $matchingSystemKeys): void {
            foreach ($patterns as $pattern) {
                $searchQuery->orWhere('transactions.note', 'like', $pattern);
            }

            $searchQuery->orWhereHas('account', function (Builder $accountQuery) use ($patterns): void {
                $accountQuery->where(function (Builder $inner) use ($patterns): void {
                    foreach ($patterns as $pattern) {
                        $inner->orWhere('name', 'like', $pattern);
                    }
                });
            });

            $searchQuery->orWhereHas('transferDestinationAccount', function (Builder $destinationQuery) use ($patterns): void {
                $destinationQuery->where(function (Builder $inner) use ($patterns): void {
                    foreach ($patterns as $pattern) {
                        $inner->orWhere('name', 'like', $pattern);
                    }
                });
            });

            $searchQuery->orWhereHas('category', function (Builder $categoryQuery) use ($patterns, $matchingSystemKeys): void {
                $categoryQuery->where(function (Builder $inner) use ($patterns, $matchingSystemKeys): void {
                    foreach ($patterns as $pattern) {
                        $inner->orWhere('name', 'like', $pattern);
                    }

                    if ($matchingSystemKeys !== []) {
                        $inner->orWhereIn('system_key', $matchingSystemKeys);
                    }
                });
            });
        });
    }

    /**
     * @return list<string>
     */
    private function buildLikePatterns(string $term): array
    {
        $escaped = fn (string $value): string => '%'.addcslashes($value, '%_\\').'%';

        return array_values(array_unique([
            $escaped($term),
            $escaped(mb_strtolower($term, 'UTF-8')),
            $escaped(mb_strtoupper($term, 'UTF-8')),
            $escaped(mb_convert_case($term, MB_CASE_TITLE, 'UTF-8')),
        ]));
    }

    /**
     * @return list<string>
     */
    private function resolveMatchingSystemCategoryKeys(string $term): array
    {
        $needle = mb_strtolower($term, 'UTF-8');
        $defaults = __('budget.categories.defaults');

        if (! is_array($defaults)) {
            return [];
        }

        $matchedKeys = [];

        foreach ($defaults as $systemKey => $label) {
            if (is_string($label) && str_contains(mb_strtolower($label, 'UTF-8'), $needle)) {
                $matchedKeys[] = (string) $systemKey;
            }
        }

        return $matchedKeys;
    }

    private function normalizeDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
