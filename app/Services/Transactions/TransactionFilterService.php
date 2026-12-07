<?php

namespace App\Services\Transactions;

use App\Models\Transaction;
use App\Models\User;
use App\Services\Family\FamilyAccessService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class TransactionFilterService
{
    public function __construct(
        private readonly FamilyAccessService $familyAccessService,
    ) {}

    /**
     * @return array{
     *     scope: string,
     *     search: ?string,
     *     type: ?string,
     *     account_id: ?int,
     *     category_id: ?int,
     *     uncategorized: bool,
     *     analytics: ?string,
     *     date_from: ?string,
     *     date_to: ?string
     * }
     */
    public function extractFromRequest(Request $request): array
    {
        $type = $request->string('type')->trim()->toString();
        $scope = $request->string('scope')->trim()->toString();
        $analytics = $request->string('analytics')->trim()->toString();

        return [
            'scope' => in_array($scope, ['all', 'mine', 'family'], true) ? $scope : 'all',
            'search' => $request->filled('search') ? $request->string('search')->trim()->toString() : null,
            'type' => in_array($type, ['expense', 'income', 'transfer'], true) ? $type : null,
            'account_id' => $request->filled('account_id') && is_numeric($request->input('account_id'))
                ? (int) $request->input('account_id')
                : null,
            'category_id' => $request->filled('category_id') && is_numeric($request->input('category_id'))
                ? (int) $request->input('category_id')
                : null,
            'uncategorized' => $request->boolean('uncategorized'),
            'analytics' => in_array($analytics, ['included', 'excluded'], true) ? $analytics : null,
            'date_from' => $this->normalizeDate($request->input('date_from')),
            'date_to' => $this->normalizeDate($request->input('date_to')),
        ];
    }

    /**
     * @param  Builder<Transaction>  $query
     * @param  array{
     *     scope?: ?string,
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
        $scope = $filters['scope'] ?? null;

        if (in_array($scope, ['mine', 'family'], true)) {
            $familyId = $this->familyAccessService->familyIdFor($userId);

            if ($scope === 'mine') {
                $query->where('transactions.user_id', $userId);
            } elseif ($familyId !== null) {
                $query->where(function (Builder $familyQuery) use ($familyId): void {
                    $familyQuery
                        ->whereHas('account', fn (Builder $accountQuery): Builder => $accountQuery->where('family_id', $familyId))
                        ->orWhereHas(
                            'transferDestinationAccount',
                            fn (Builder $destinationQuery): Builder => $destinationQuery->where('family_id', $familyId),
                        );
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if (filled($filters['search'] ?? null)) {
            $this->applySearch($query, (string) $filters['search']);
        }

        if (in_array($filters['type'] ?? null, ['expense', 'income', 'transfer'], true)) {
            $query->where('transactions.type', $filters['type']);
        }

        if (filled($filters['account_id'] ?? null)) {
            $accountId = (int) $filters['account_id'];
            $accessibleAccountIds = $this->familyAccessService
                ->accessibleAccountsQuery($userId)
                ->pluck('id')
                ->all();

            if (! in_array($accountId, $accessibleAccountIds, true)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where(function (Builder $accountFilterQuery) use ($accountId): void {
                    $accountFilterQuery
                        ->where('transactions.account_id', $accountId)
                        ->orWhere('transactions.transfer_destination_account_id', $accountId);
                });
            }
        }

        if (filled($filters['category_id'] ?? null)) {
            $matchingCategoryIds = $this->familyAccessService->matchingCategoryIds(
                $userId,
                (int) $filters['category_id'],
            );

            if ($matchingCategoryIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('transactions.category_id', $matchingCategoryIds);
            }
        }

        if (! empty($filters['uncategorized'])) {
            $query
                ->whereNull('transactions.category_id')
                ->where('transactions.type', '!=', 'transfer');
        }

        if (($filters['analytics'] ?? null) === 'included') {
            $query->where('transactions.exclude_from_analytics', false);
        } elseif (($filters['analytics'] ?? null) === 'excluded') {
            $query->where('transactions.exclude_from_analytics', true);
        }

        $timezone = $user instanceof User
            ? $user->preferredTimezone()
            : (auth()->user() instanceof User ? auth()->user()->preferredTimezone() : User::DEFAULT_TIMEZONE);

        $dateFrom = $this->normalizeDate($filters['date_from'] ?? null);

        if ($dateFrom !== null) {
            $query->where('transactions.happened_at', '>=', Carbon::parse($dateFrom, $timezone)->startOfDay()->utc());
        }

        $dateTo = $this->normalizeDate($filters['date_to'] ?? null);

        if ($dateTo !== null) {
            $query->where('transactions.happened_at', '<=', Carbon::parse($dateTo, $timezone)->endOfDay()->utc());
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
