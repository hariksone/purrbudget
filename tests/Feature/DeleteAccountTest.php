<?php

use App\Filament\Pages\Auth\EditProfile;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\RecurringTransaction;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('user can permanently delete own account and all related data after confirming current password', function () {
    $user = User::factory()->create([
        'email' => 'victim@example.com',
        'password' => 'secret-password-123',
        'telegram_id' => '555444',
        'telegram_chat_id' => '555444',
    ]);
    $otherUser = User::factory()->create([
        'email' => 'survivor@example.com',
    ]);

    $account = Account::factory()->create(['user_id' => $user->id]);
    $otherAccount = Account::factory()->create(['user_id' => $otherUser->id]);
    $user->update(['telegram_default_account_id' => $account->id]);

    $parentCategory = Category::factory()->create(['user_id' => $user->id, 'type' => 'expense']);
    $childCategory = Category::factory()->create([
        'user_id' => $user->id,
        'parent_id' => $parentCategory->id,
        'type' => 'expense',
    ]);
    $otherCategory = Category::factory()->create(['user_id' => $otherUser->id, 'type' => 'expense']);

    CategoryRule::factory()->create(['user_id' => $user->id, 'category_id' => $childCategory->id]);
    CategoryRule::factory()->create(['user_id' => $otherUser->id, 'category_id' => $otherCategory->id]);

    Budget::factory()->create(['user_id' => $user->id, 'category_id' => $childCategory->id]);
    Budget::factory()->create(['user_id' => $otherUser->id, 'category_id' => $otherCategory->id]);

    RecurringTransaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => $childCategory->id,
    ]);
    RecurringTransaction::factory()->create([
        'user_id' => $otherUser->id,
        'account_id' => $otherAccount->id,
        'category_id' => $otherCategory->id,
    ]);

    SavingsGoal::factory()->create(['user_id' => $user->id, 'account_id' => $account->id]);
    SavingsGoal::factory()->create(['user_id' => $otherUser->id, 'account_id' => $otherAccount->id]);

    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => $childCategory->id,
        'created_by' => $user->id,
    ]);
    Transaction::factory()->create([
        'user_id' => $otherUser->id,
        'account_id' => $otherAccount->id,
        'category_id' => $otherCategory->id,
        'created_by' => $otherUser->id,
    ]);

    DB::table('passkeys')->insert([
        'user_id' => $user->id,
        'name' => 'MacBook Touch ID',
        'credential_id' => 'cred-user-1',
        'credential' => json_encode(['id' => 'cred-user-1']),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('sessions')->insert([
        'id' => 'session-user-1',
        'user_id' => $user->id,
        'payload' => 'test',
        'last_activity' => now()->timestamp,
    ]);
    DB::table('password_reset_tokens')->insert([
        'email' => $user->email,
        'token' => 'reset-token',
        'created_at' => now(),
    ]);

    $this->actingAs($user);

    // Wrong password must fail validation and keep the user intact
    Livewire::test(EditProfile::class)
        ->callAction('deleteAccount', [
            'current_password' => 'wrong-password',
        ])
        ->assertHasActionErrors(['current_password']);

    expect(User::query()->whereKey($user->id)->exists())->toBeTrue();

    // Correct password deletes user and all related rows, logs out, and redirects to login
    Livewire::test(EditProfile::class)
        ->callAction('deleteAccount', [
            'current_password' => 'secret-password-123',
        ])
        ->assertHasNoActionErrors()
        ->assertRedirect('/login');

    $this->assertGuest();

    expect(User::query()->whereKey($user->id)->exists())->toBeFalse()
        ->and(Account::query()->where('user_id', $user->id)->count())->toBe(0)
        ->and(Category::query()->where('user_id', $user->id)->count())->toBe(0)
        ->and(CategoryRule::query()->where('user_id', $user->id)->count())->toBe(0)
        ->and(Budget::query()->where('user_id', $user->id)->count())->toBe(0)
        ->and(RecurringTransaction::query()->where('user_id', $user->id)->count())->toBe(0)
        ->and(SavingsGoal::query()->where('user_id', $user->id)->count())->toBe(0)
        ->and(Transaction::query()->where('user_id', $user->id)->count())->toBe(0)
        ->and(DB::table('passkeys')->where('user_id', $user->id)->count())->toBe(0)
        ->and(DB::table('sessions')->where('user_id', $user->id)->count())->toBe(0)
        ->and(DB::table('password_reset_tokens')->where('email', 'victim@example.com')->count())->toBe(0);

    // Another user's data remains untouched
    expect(User::query()->whereKey($otherUser->id)->exists())->toBeTrue()
        ->and(Account::query()->where('user_id', $otherUser->id)->count())->toBe(1)
        ->and(CategoryRule::query()->where('user_id', $otherUser->id)->count())->toBe(1)
        ->and(Budget::query()->where('user_id', $otherUser->id)->count())->toBe(1)
        ->and(RecurringTransaction::query()->where('user_id', $otherUser->id)->count())->toBe(1)
        ->and(SavingsGoal::query()->where('user_id', $otherUser->id)->count())->toBe(1)
        ->and(Transaction::query()->where('user_id', $otherUser->id)->count())->toBe(1);
});

test('telegram-only user can delete own account by typing DELETE confirmation phrase', function () {
    $telegramUser = User::factory()->create([
        'email' => 'tg_777888@telegram.purrbudget.local',
        'telegram_id' => '777888',
        'telegram_chat_id' => '777888',
    ]);

    $account = Account::factory()->create(['user_id' => $telegramUser->id]);
    Transaction::factory()->create([
        'user_id' => $telegramUser->id,
        'account_id' => $account->id,
        'created_by' => $telegramUser->id,
    ]);

    $this->actingAs($telegramUser);

    Livewire::test(EditProfile::class)
        ->callAction('deleteAccount', [
            'confirmation' => 'nope',
        ])
        ->assertHasActionErrors(['confirmation']);

    expect(User::query()->whereKey($telegramUser->id)->exists())->toBeTrue();

    Livewire::test(EditProfile::class)
        ->callAction('deleteAccount', [
            'confirmation' => 'DELETE',
        ])
        ->assertHasNoActionErrors()
        ->assertRedirect('/login');

    $this->assertGuest();

    expect(User::query()->whereKey($telegramUser->id)->exists())->toBeFalse()
        ->and(Account::query()->where('user_id', $telegramUser->id)->count())->toBe(0)
        ->and(Transaction::query()->where('user_id', $telegramUser->id)->count())->toBe(0);
});
