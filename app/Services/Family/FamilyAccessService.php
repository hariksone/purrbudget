<?php

namespace App\Services\Family;

use App\Models\Account;
use App\Models\Budget;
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
