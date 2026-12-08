<?php

namespace App\Services\Users;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\FamilyMember;
use App\Models\McpOAuthAuthorizationCode;
use App\Models\McpOAuthClient;
use App\Models\McpToken;
use App\Models\RecurringTransaction;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DeleteUserAccountService
{
    public function delete(User $user): void
    {
        $userId = (int) $user->getKey();
        $email = $user->email;

        DB::transaction(function () use ($user, $userId, $email): void {
            $user->forceFill([
                'telegram_default_account_id' => null,
            ])->saveQuietly();

            $ownedFamilyIds = Family::query()->where('owner_id', $userId)->pluck('id');

            if ($ownedFamilyIds->isNotEmpty()) {
                Account::query()->whereIn('family_id', $ownedFamilyIds)->update(['family_id' => null]);
                Budget::query()->whereIn('family_id', $ownedFamilyIds)->update(['family_id' => null]);
                SavingsGoal::query()->whereIn('family_id', $ownedFamilyIds)->update(['family_id' => null]);
                FamilyInvitation::query()->whereIn('family_id', $ownedFamilyIds)->delete();
                FamilyMember::query()->whereIn('family_id', $ownedFamilyIds)->delete();
                Family::query()->whereIn('id', $ownedFamilyIds)->delete();
            }

            FamilyInvitation::query()->where('invited_by', $userId)->delete();
            FamilyInvitation::query()->where('accepted_by', $userId)->update(['accepted_by' => null]);
            FamilyMember::query()->where('user_id', $userId)->delete();

            Transaction::query()->where('user_id', $userId)->delete();
            RecurringTransaction::query()->where('user_id', $userId)->delete();
            Budget::query()->where('user_id', $userId)->delete();
            CategoryRule::query()->where('user_id', $userId)->delete();
            SavingsGoal::query()->where('user_id', $userId)->delete();
            McpOAuthAuthorizationCode::query()->where('user_id', $userId)->delete();
            McpToken::query()->where('user_id', $userId)->delete();
            McpOAuthClient::query()->where('user_id', $userId)->delete();
            Account::query()->where('user_id', $userId)->delete();

            Category::query()->where('user_id', $userId)->update(['parent_id' => null]);
            Category::query()->where('user_id', $userId)->delete();

            if (Schema::hasTable('passkeys')) {
                DB::table('passkeys')->where('user_id', $userId)->delete();
            }

            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $userId)->delete();
            }

            if (Schema::hasTable('password_reset_tokens') && filled($email)) {
                DB::table('password_reset_tokens')->where('email', $email)->delete();
            }

            $user->delete();
        });
    }
}
