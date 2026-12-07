<?php

namespace App\Services\Family;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\FamilyMember;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class FamilyAccessService
{
    public function membershipFor(User|int|null $user): ?FamilyMember
    {
        $userId = $this->resolveUserId($user);

        if ($userId === null) {
            return null;
        }

        return FamilyMember::query()
            ->where('user_id', $userId)
            ->with('family')
            ->first();
    }

    public function familyIdFor(User|int|null $user): ?int
    {
        $membership = $this->membershipFor($user);

        return $membership?->family_id !== null ? (int) $membership->family_id : null;
    }

    public function roleFor(User|int|null $user): ?string
    {
        return $this->membershipFor($user)?->role;
    }

    public function isOwner(User|int|null $user): bool
    {
        return $this->roleFor($user) === 'owner';
    }

    public function canEditFamilyResources(User|int|null $user): bool
    {
        return in_array($this->roleFor($user), ['owner', 'editor'], true);
    }

    /**
     * @return list<int>
     */
    public function familyMemberUserIds(User|int|null $user): array
    {
        $userId = $this->resolveUserId($user);

        if ($userId === null) {
            return [];
        }

        $familyId = $this->familyIdFor($userId);

        if ($familyId === null) {
            return [$userId];
        }

        $memberIds = FamilyMember::query()
            ->where('family_id', $familyId)
            ->pluck('user_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        return array_values(array_unique([$userId, ...$memberIds]));
    }

    /**
     * Resolve all category IDs that match the selected category across family members
     * (by system_key or custom name+type) as well as descendant subcategories.
     *
     * @return list<int>
     */
    public function matchingCategoryIds(User|int|null $user, int $selectedCategoryId): array
    {
        $memberUserIds = $this->familyMemberUserIds($user);

        if ($memberUserIds === []) {
            return [];
        }

        $selected = Category::query()
            ->whereKey($selectedCategoryId)
            ->whereIn('user_id', $memberUserIds)
            ->first();

        if (! $selected instanceof Category) {
            return [];
        }

        $matchedIds = [(int) $selected->getKey()];

        if (count($memberUserIds) > 1) {
            if (filled($selected->system_key)) {
                $siblingIds = Category::query()
                    ->whereIn('user_id', $memberUserIds)
                    ->where('system_key', $selected->system_key)
                    ->pluck('id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();

                $matchedIds = array_values(array_unique([...$matchedIds, ...$siblingIds]));
            } else {
                $normalizedName = mb_strtolower(trim((string) $selected->name), 'UTF-8');

                $siblingIds = Category::query()
                    ->whereIn('user_id', $memberUserIds)
                    ->where('type', $selected->type)
                    ->get(['id', 'name'])
                    ->filter(static fn (Category $category): bool => mb_strtolower(trim((string) $category->name), 'UTF-8') === $normalizedName)
                    ->pluck('id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();

                $matchedIds = array_values(array_unique([...$matchedIds, ...$siblingIds]));
            }
        }

        // Include descendant subcategories (e.g., filtering by parent "Transport" also matches "Taxi").
        $frontier = $matchedIds;

        for ($depth = 0; $depth < 5 && $frontier !== []; $depth++) {
            $childIds = Category::query()
                ->whereIn('user_id', $memberUserIds)
                ->whereIn('parent_id', $frontier)
                ->whereNotIn('id', $matchedIds)
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            if ($childIds === []) {
                break;
            }

            $matchedIds = array_values(array_unique([...$matchedIds, ...$childIds]));
            $frontier = $childIds;
        }

        return $matchedIds;
    }

    /**
     * @return array<int, string>
     */
    public function filterCategoryOptions(User|int|null $user): array
    {
        $userId = $this->resolveUserId($user);

        if ($userId === null) {
            return [];
        }

        $memberUserIds = $this->familyMemberUserIds($userId);

        $categories = Category::query()
            ->whereIn('user_id', $memberUserIds)
            ->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$userId])
            ->orderBy('name')
            ->get();

        $seenSystemKeys = [];
        $seenCustomKeys = [];
        $options = [];

        foreach ($categories as $category) {
            if (filled($category->system_key)) {
                $sysKey = (string) $category->system_key;

                if (isset($seenSystemKeys[$sysKey])) {
                    continue;
                }

                $seenSystemKeys[$sysKey] = true;
            } else {
                $customKey = $category->type.':'.mb_strtolower(trim((string) $category->name), 'UTF-8');

                if (isset($seenCustomKeys[$customKey])) {
                    continue;
                }

                $seenCustomKeys[$customKey] = true;
            }

            $options[(int) $category->getKey()] = $category->display_name;
        }

        asort($options, SORT_NATURAL | SORT_FLAG_CASE);

        return $options;
    }

    /**
     * Resolve an equivalent category belonging to $targetUserId (by system_key or
     * case-insensitive name+type), falling back to $sourceCategory if none exists.
     */
    public function resolveEquivalentCategoryForOwner(int $targetUserId, Category $sourceCategory): Category
    {
        if ((int) $sourceCategory->user_id === $targetUserId) {
            return $sourceCategory;
        }

        if (filled($sourceCategory->system_key)) {
            $match = Category::query()
                ->where('user_id', $targetUserId)
                ->where('system_key', $sourceCategory->system_key)
                ->first();

            if ($match instanceof Category) {
                return $match;
            }
        }

        $normalizedName = mb_strtolower(trim((string) $sourceCategory->name), 'UTF-8');

        $matchByName = Category::query()
            ->where('user_id', $targetUserId)
            ->where('type', $sourceCategory->type)
            ->get()
            ->first(static fn (Category $category): bool => mb_strtolower(trim((string) $category->name), 'UTF-8') === $normalizedName);

        return $matchByName instanceof Category ? $matchByName : $sourceCategory;
    }

    /**
     * @return Builder<Account>
     */
    public function accessibleAccountsQuery(User|int|null $user, string $scope = 'all'): Builder
    {
        $userId = $this->resolveUserId($user);

        if ($userId === null) {
            return Account::query()->whereRaw('1 = 0');
        }

        $familyId = $this->familyIdFor($userId);

        return Account::query()->where(function (Builder $query) use ($userId, $familyId, $scope): void {
            if ($scope === 'mine') {
                $query->where('accounts.user_id', $userId);

                return;
            }

            if ($scope === 'family') {
                if ($familyId !== null) {
                    $query->where('accounts.family_id', $familyId);
                } else {
                    $query->whereRaw('1 = 0');
                }

                return;
            }

            $query->where('accounts.user_id', $userId);

            if ($familyId !== null) {
                $query->orWhere('accounts.family_id', $familyId);
            }
        });
    }

    /**
     * @return Builder<Account>
     */
    public function writableAccountsQuery(User|int|null $user): Builder
    {
        $userId = $this->resolveUserId($user);

        if ($userId === null) {
            return Account::query()->whereRaw('1 = 0');
        }

        $membership = $this->membershipFor($userId);
        $canEditFamily = $membership !== null && in_array($membership->role, ['owner', 'editor'], true);

        return Account::query()->where(function (Builder $query) use ($userId, $membership, $canEditFamily): void {
            $query->where('accounts.user_id', $userId);

            if ($canEditFamily) {
                $query->orWhere('accounts.family_id', $membership->family_id);
            }
        });
    }

    /**
     * @return Builder<Transaction>
     */
    public function accessibleTransactionsQuery(User|int|null $user, string $scope = 'all'): Builder
    {
        $userId = $this->resolveUserId($user);

        if ($userId === null) {
            return Transaction::query()->whereRaw('1 = 0');
        }

        $familyId = $this->familyIdFor($userId);

        return Transaction::query()->where(function (Builder $query) use ($userId, $familyId, $scope): void {
            if ($scope === 'mine') {
                $query->where('transactions.user_id', $userId);

                return;
            }

            if ($scope === 'family') {
                if ($familyId === null) {
                    $query->whereRaw('1 = 0');

                    return;
                }

                $this->whereTransactionInFamily($query, $familyId);

                return;
            }

            $query->where('transactions.user_id', $userId);

            if ($familyId !== null) {
                $query->orWhere(fn (Builder $familyQuery) => $this->whereTransactionInFamily($familyQuery, $familyId));
            }
        });
    }

    /**
     * @return Builder<Budget>
     */
    public function accessibleBudgetsQuery(User|int|null $user, string $scope = 'all'): Builder
    {
        $userId = $this->resolveUserId($user);

        if ($userId === null) {
            return Budget::query()->whereRaw('1 = 0');
        }

        $familyId = $this->familyIdFor($userId);

        return Budget::query()->where(function (Builder $query) use ($userId, $familyId, $scope): void {
            if ($scope === 'mine') {
                $query->where('budgets.user_id', $userId);

                return;
            }

            if ($scope === 'family') {
                if ($familyId !== null) {
                    $query->where('budgets.family_id', $familyId);
                } else {
                    $query->whereRaw('1 = 0');
                }

                return;
            }

            $query->where('budgets.user_id', $userId);

            if ($familyId !== null) {
                $query->orWhere('budgets.family_id', $familyId);
            }
        });
    }

    /**
     * @return Builder<SavingsGoal>
     */
    public function accessibleSavingsGoalsQuery(User|int|null $user, string $scope = 'all'): Builder
    {
        $userId = $this->resolveUserId($user);

        if ($userId === null) {
            return SavingsGoal::query()->whereRaw('1 = 0');
        }

        $familyId = $this->familyIdFor($userId);

        return SavingsGoal::query()->where(function (Builder $query) use ($userId, $familyId, $scope): void {
            if ($scope === 'mine') {
                $query->where('savings_goals.user_id', $userId);

                return;
            }

            if ($scope === 'family') {
                if ($familyId !== null) {
                    $query->where('savings_goals.family_id', $familyId);
                } else {
                    $query->whereRaw('1 = 0');
                }

                return;
            }

            $query->where('savings_goals.user_id', $userId);

            if ($familyId !== null) {
                $query->orWhere('savings_goals.family_id', $familyId);
            }
        });
    }

    public function canManageAccount(User|int|null $user, Account $account): bool
    {
        $userId = $this->resolveUserId($user);

        return $userId !== null && (int) $account->user_id === $userId;
    }

    public function canTransactOnAccount(User|int|null $user, Account $account): bool
    {
        $userId = $this->resolveUserId($user);

        if ($userId === null) {
            return false;
        }

        if ((int) $account->user_id === $userId) {
            return true;
        }

        $membership = $this->membershipFor($userId);

        return $membership !== null
            && $account->family_id !== null
            && (int) $account->family_id === (int) $membership->family_id
            && in_array($membership->role, ['owner', 'editor'], true);
    }

    public function canEditTransaction(User|int|null $user, Transaction $transaction): bool
    {
        $userId = $this->resolveUserId($user);

        if ($userId === null) {
            return false;
        }

        if ((int) $transaction->user_id === $userId) {
            return true;
        }

        $membership = $this->membershipFor($userId);

        if ($membership === null || ! in_array($membership->role, ['owner', 'editor'], true)) {
            return false;
        }

        $accountFamilyId = $transaction->account?->family_id ?? $transaction->account()->value('family_id');
        $destinationFamilyId = $transaction->transferDestinationAccount?->family_id
            ?? ($transaction->transfer_destination_account_id !== null
                ? $transaction->transferDestinationAccount()->value('family_id')
                : null);

        return ($accountFamilyId !== null && (int) $accountFamilyId === (int) $membership->family_id)
            || ($destinationFamilyId !== null && (int) $destinationFamilyId === (int) $membership->family_id);
    }

    public function canEditBudget(User|int|null $user, Budget $budget): bool
    {
        $userId = $this->resolveUserId($user);

        if ($userId === null) {
            return false;
        }

        if ((int) $budget->user_id === $userId) {
            return true;
        }

        $membership = $this->membershipFor($userId);

        return $membership !== null
            && $budget->family_id !== null
            && (int) $budget->family_id === (int) $membership->family_id
            && in_array($membership->role, ['owner', 'editor'], true);
    }

    public function canEditSavingsGoal(User|int|null $user, SavingsGoal $goal): bool
    {
        $userId = $this->resolveUserId($user);

        if ($userId === null) {
            return false;
        }

        if ((int) $goal->user_id === $userId) {
            return true;
        }

        $membership = $this->membershipFor($userId);

        return $membership !== null
            && $goal->family_id !== null
            && (int) $goal->family_id === (int) $membership->family_id
            && in_array($membership->role, ['owner', 'editor'], true);
    }

    /**
     * @param  Builder<Transaction>  $query
     */
    private function whereTransactionInFamily(Builder $query, int $familyId): void
    {
        $query
            ->whereHas('account', fn (Builder $accountQuery): Builder => $accountQuery->where('family_id', $familyId))
            ->orWhereHas(
                'transferDestinationAccount',
                fn (Builder $destinationQuery): Builder => $destinationQuery->where('family_id', $familyId),
            );
    }

    private function resolveUserId(User|int|null $user): ?int
    {
        if ($user instanceof User) {
            return (int) $user->getKey();
        }

        return is_int($user) && $user > 0 ? $user : null;
    }
}
