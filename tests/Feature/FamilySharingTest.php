<?php

use App\Filament\Pages\FamilySettings;
use App\Filament\Resources\Accounts\AccountResource;
use App\Filament\Resources\Accounts\Pages\ManageAccounts;
use App\Filament\Resources\Budgets\BudgetResource;
use App\Filament\Resources\SavingsGoals\Pages\ManageSavingsGoals;
use App\Filament\Resources\SavingsGoals\SavingsGoalResource;
use App\Filament\Resources\Transactions\Pages\CreateTransaction;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Filament\Widgets\AccountsBalanceOverview;
use App\Filament\Widgets\BudgetOverview;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\FamilyMember;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budgets\BudgetProgressService;
use App\Services\Family\FamilyService;
use App\Services\Users\DeleteUserAccountService;
use App\Support\MoneyFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('owner can create family generate invite link accept invite enforce single family per user and manage roles', function () {
    $owner = User::factory()->create(['name' => 'Іван']);
    $partner = User::factory()->create(['name' => 'Олена']);
    $thirdUser = User::factory()->create(['name' => 'Олег']);

    $this->actingAs($owner)
        ->get('/family')
        ->assertSuccessful();

    Livewire::test(FamilySettings::class)
        ->callAction('createFamily', ['name' => 'Наша сімʼя'])
        ->assertNotified();

    $family = Family::query()->where('owner_id', $owner->id)->firstOrFail();

    expect($family->name)->toBe('Наша сімʼя')
        ->and(FamilyMember::query()->where('family_id', $family->id)->where('user_id', $owner->id)->value('role'))->toBe('owner');

    Livewire::test(FamilySettings::class)
        ->callAction('createInvitation', ['role' => 'editor'])
        ->assertNotified();

    $invitation = FamilyInvitation::query()->where('family_id', $family->id)->firstOrFail();

    // Guest opening invite link sees invitation page and stores intended URL
    auth()->logout();
    $this->get(route('family.invitations.show', ['token' => $invitation->token]))
        ->assertSuccessful()
        ->assertSee('Наша сімʼя')
        ->assertSessionHas('url.intended', route('family.invitations.show', ['token' => $invitation->token]));

    // Partner accepts invitation
    $this->actingAs($partner)
        ->post(route('family.invitations.accept', ['token' => $invitation->token]))
        ->assertRedirect('/family');

    $partnerMembership = FamilyMember::query()->where('user_id', $partner->id)->firstOrFail();

    expect($partnerMembership->family_id)->toBe($family->id)
        ->and($partnerMembership->role)->toBe('editor')
        ->and($invitation->fresh()->accepted_at)->not->toBeNull();

    // Single-use invite cannot be reused by a third user
    $this->actingAs($thirdUser)
        ->post(route('family.invitations.accept', ['token' => $invitation->token]))
        ->assertRedirect('/family');

    expect(FamilyMember::query()->where('user_id', $thirdUser->id)->exists())->toBeFalse();

    // Partner cannot join a second family (1 family per user)
    $secondFamily = app(FamilyService::class)->createFamily($thirdUser, 'Інша сімʼя');
    $secondInvite = app(FamilyService::class)->createInvitation($secondFamily, $thirdUser, 'viewer');

    $this->actingAs($partner)
        ->post(route('family.invitations.accept', ['token' => $secondInvite->token]))
        ->assertRedirect('/family');

    expect(FamilyMember::query()->where('user_id', $partner->id)->value('family_id'))->toBe($family->id);

    // Owner toggles partner role editor -> viewer -> editor, then partner leaves
    $this->actingAs($owner);

    Livewire::test(FamilySettings::class)
        ->call('toggleMemberRole', $partnerMembership->id)
        ->assertNotified();

    expect($partnerMembership->fresh()->role)->toBe('viewer');

    // Partner leaves family -> shared accounts become private again
    $partnerSharedAccount = Account::factory()->create([
        'user_id' => $partner->id,
        'family_id' => $family->id,
    ]);

    $this->actingAs($partner);

    Livewire::test(FamilySettings::class)
        ->callAction('leaveFamily')
        ->assertNotified();

    expect(FamilyMember::query()->where('user_id', $partner->id)->exists())->toBeFalse()
        ->and($partnerSharedAccount->fresh()->family_id)->toBeNull();
});

test('selective account sharing respects editor and viewer permissions and hides private accounts', function () {
    $owner = User::factory()->create(['name' => 'Іван']);
    $editor = User::factory()->create(['name' => 'Олена']);
    $viewer = User::factory()->create(['name' => 'Максим']);

    $familyService = app(FamilyService::class);
    $family = $familyService->createFamily($owner, 'Сімʼя');

    $editorInvite = $familyService->createInvitation($family, $owner, 'editor');
    $familyService->acceptInvitation($editorInvite, $editor);

    $viewerInvite = $familyService->createInvitation($family, $owner, 'viewer');
    $familyService->acceptInvitation($viewerInvite, $viewer);

    $privateAccount = Account::factory()->create([
        'user_id' => $owner->id,
        'family_id' => null,
        'name' => 'Приватна картка',
        'opening_balance' => 5000,
        'balance' => 5000,
    ]);

    $this->actingAs($owner);

    Livewire::test(ManageAccounts::class)
        ->callAction('create', [
            'name' => 'Сімейна картка',
            'type' => 'card',
            'currency' => 'UAH',
            'opening_balance' => 2000,
            'share_with_family' => true,
            'is_archived' => false,
        ])
        ->assertHasNoActionErrors();

    $sharedAccount = Account::query()->where('name', 'Сімейна картка')->firstOrFail();
    expect($sharedAccount->family_id)->toBe($family->id);

    $privateTransaction = Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $privateAccount->id,
        'created_by' => $owner->id,
        'type' => 'expense',
        'amount' => 300,
        'note' => 'Приватна покупка',
    ]);

    // Editor sees shared account, does NOT see private account, cannot edit/delete owner's account itself
    $this->actingAs($editor)
        ->get('/accounts')
        ->assertSuccessful()
        ->assertSee('Сімейна картка')
        ->assertDontSee('Приватна картка');

    expect(AccountResource::canEdit($sharedAccount))->toBeFalse()
        ->and(AccountResource::canDelete($sharedAccount))->toBeFalse();

    // Editor CAN record a transaction on the shared account (attributed to editor in created_by, owner in user_id)
    $editorGroceries = Category::query()
        ->where('user_id', $editor->id)
        ->where('system_key', 'expense_groceries')
        ->firstOrFail();

    Livewire::test(CreateTransaction::class)
        ->fillForm([
            'type' => 'expense',
            'account_id' => $sharedAccount->id,
            'category_id' => $editorGroceries->id,
            'amount' => 450,
            'happened_at' => now()->toDateTimeString(),
            'note' => 'Продукти на вечерю',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $sharedTransaction = Transaction::query()->where('note', 'Продукти на вечерю')->firstOrFail();

    expect($sharedTransaction->user_id)->toBe($owner->id)
        ->and($sharedTransaction->created_by)->toBe($editor->id)
        ->and((float) $sharedAccount->fresh()->balance)->toBe(1550.0)
        ->and(TransactionResource::canEdit($sharedTransaction))->toBeTrue()
        ->and(TransactionResource::canDelete($sharedTransaction))->toBeTrue();

    // Owner sees editor's transaction with author name in timeline
    $this->actingAs($owner)
        ->get('/transactions')
        ->assertSuccessful()
        ->assertSee('Продукти на вечерю')
        ->assertSee('Олена');

    // Viewer can SEE shared transaction, CANNOT see private transaction, CANNOT create/edit/delete on shared account
    $this->actingAs($viewer)
        ->get('/transactions')
        ->assertSuccessful()
        ->assertSee('Продукти на вечерю')
        ->assertDontSee('Приватна покупка');

    expect(TransactionResource::canEdit($sharedTransaction))->toBeFalse()
        ->and(TransactionResource::canDelete($sharedTransaction))->toBeFalse();

    Livewire::test(CreateTransaction::class)
        ->fillForm([
            'type' => 'expense',
            'account_id' => $sharedAccount->id,
            'amount' => 100,
            'happened_at' => now()->toDateTimeString(),
        ])
        ->call('create')
        ->assertHasFormErrors(['account_id']);
});

test('shared budgets savings goals dashboard scopes and csv exports work across family members', function () {
    $owner = User::factory()->create(['name' => 'Іван']);
    $editor = User::factory()->create(['name' => 'Олена']);
    $viewer = User::factory()->create(['name' => 'Максим']);

    $familyService = app(FamilyService::class);
    $family = $familyService->createFamily($owner, 'Бюджет родини');
    $familyService->acceptInvitation($familyService->createInvitation($family, $owner, 'editor'), $editor);
    $familyService->acceptInvitation($familyService->createInvitation($family, $owner, 'viewer'), $viewer);

    $sharedAccount = Account::factory()->create([
        'user_id' => $owner->id,
        'family_id' => $family->id,
        'name' => 'Спільний гаманець',
        'currency' => 'UAH',
        'opening_balance' => 3000,
        'balance' => 3000,
    ]);
    $editorPrivateAccount = Account::factory()->create([
        'user_id' => $editor->id,
        'family_id' => null,
        'name' => 'Особиста Олени',
        'currency' => 'UAH',
        'opening_balance' => 1000,
        'balance' => 1000,
    ]);

    $ownerGroceries = Category::query()->where('user_id', $owner->id)->where('system_key', 'expense_groceries')->firstOrFail();
    $editorGroceries = Category::query()->where('user_id', $editor->id)->where('system_key', 'expense_groceries')->firstOrFail();

    $familyBudget = Budget::factory()->create([
        'user_id' => $owner->id,
        'family_id' => $family->id,
        'category_id' => $ownerGroceries->id,
        'amount' => 1000,
        'currency' => 'UAH',
        'month' => null,
    ]);

    // Both owner (owner's groceries category) and editor (editor's groceries category) spend on shared account
    Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $sharedAccount->id,
        'category_id' => $ownerGroceries->id,
        'created_by' => $owner->id,
        'type' => 'expense',
        'amount' => 400,
        'note' => 'Іван продукти',
        'happened_at' => now(),
    ]);
    Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $sharedAccount->id,
        'category_id' => $editorGroceries->id,
        'created_by' => $editor->id,
        'type' => 'expense',
        'amount' => 500,
        'note' => 'Олена продукти',
        'happened_at' => now(),
    ]);
    Transaction::factory()->create([
        'user_id' => $editor->id,
        'account_id' => $editorPrivateAccount->id,
        'category_id' => $editorGroceries->id,
        'created_by' => $editor->id,
        'type' => 'expense',
        'amount' => 200,
        'note' => 'Особиста витрата Олени',
        'happened_at' => now(),
    ]);

    // Family budget aggregates 400 + 500 = 900 (90% warning) across shared accounts by system_key
    $progress = app(BudgetProgressService::class)->progressForUser($editor, scope: 'family');

    expect($progress)->toHaveCount(1)
        ->and($progress[0]['spent'])->toBe(900.0)
        ->and($progress[0]['status'])->toBe('warning');

    // Shared savings goal: editor can contribute, viewer can only view
    $sharedGoal = SavingsGoal::factory()->create([
        'user_id' => $owner->id,
        'family_id' => $family->id,
        'name' => 'Сімейна відпустка',
        'target_amount' => 10000,
        'current_amount' => 2000,
        'currency' => 'UAH',
    ]);

    $this->actingAs($editor);
    expect(BudgetResource::canEdit($familyBudget))->toBeTrue()
        ->and(SavingsGoalResource::canEdit($sharedGoal))->toBeTrue();

    Livewire::test(ManageSavingsGoals::class)
        ->callTableAction('contribute', $sharedGoal, ['amount' => 1500])
        ->assertNotified();

    expect((float) $sharedGoal->fresh()->current_amount)->toBe(3500.0);

    // Dashboard scope filter for editor: family = 2100 UAH, mine = 800 UAH, all = 2900 UAH
    Livewire::test(BudgetOverview::class, ['pageFilters' => ['scope' => 'family']])
        ->assertSee(MoneyFormatter::format(2100, 'UAH'));

    Livewire::test(BudgetOverview::class, ['pageFilters' => ['scope' => 'mine']])
        ->assertSee(MoneyFormatter::format(800, 'UAH'));

    Livewire::test(AccountsBalanceOverview::class, ['pageFilters' => ['scope' => 'family']])
        ->assertSee('Спільний гаманець')
        ->assertDontSee('Особиста Олени');

    // Filtered CSV export respects scope=family and scope=mine
    $familyCsv = $this->actingAs($editor)->get(route('exports.transactions.csv', ['scope' => 'family']))->streamedContent();
    expect($familyCsv)
        ->toContain('Іван продукти')
        ->toContain('Олена продукти')
        ->not->toContain('Особиста витрата Олени');

    $this->actingAs($viewer);
    expect(BudgetResource::canEdit($familyBudget))->toBeFalse()
        ->and(SavingsGoalResource::canEdit($sharedGoal))->toBeFalse();

    // Deleting owner account cleanly unshares partner's entities and deletes family without touching partner
    $partnerSharedGoal = SavingsGoal::factory()->create([
        'user_id' => $editor->id,
        'family_id' => $family->id,
        'name' => 'Ціль Олени',
    ]);

    app(DeleteUserAccountService::class)->delete($owner);

    expect(Family::query()->whereKey($family->id)->exists())->toBeFalse()
        ->and($partnerSharedGoal->fresh()->family_id)->toBeNull()
        ->and(User::query()->whereKey($editor->id)->exists())->toBeTrue();
});
