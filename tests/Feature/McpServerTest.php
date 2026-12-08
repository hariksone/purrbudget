<?php

use App\Filament\Pages\Auth\EditProfile;
use App\Mcp\Prompts\CategorizeUncategorizedPrompt;
use App\Mcp\Prompts\MonthlyFinancialReviewPrompt;
use App\Mcp\Resources\CurrentMonthSnapshotResource;
use App\Mcp\Resources\ProfileResource;
use App\Mcp\Servers\PurrBudgetServer;
use App\Mcp\Tools\ContributeSavingsGoalTool;
use App\Mcp\Tools\CreateCategoryRuleTool;
use App\Mcp\Tools\CreateTransactionTool;
use App\Mcp\Tools\GetBudgetsProgressTool;
use App\Mcp\Tools\GetFinancialOverviewTool;
use App\Mcp\Tools\ListAccountsTool;
use App\Mcp\Tools\ListCategoriesAndRulesTool;
use App\Mcp\Tools\ListRecurringTransactionsTool;
use App\Mcp\Tools\ListSavingsGoalsTool;
use App\Mcp\Tools\ListTransactionsTool;
use App\Mcp\Tools\UpdateTransactionTool;
use App\Mcp\Tools\UpsertBudgetTool;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\ExchangeRate;
use App\Models\Family;
use App\Models\FamilyMember;
use App\Models\McpToken;
use App\Models\RecurringTransaction;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Mcp\McpTokenService;
use App\Services\Users\DeleteUserAccountService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\Fluent\AssertableJson;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('rejects unauthenticated, invalid, expired, and revoked MCP HTTP requests with 401', function (): void {
    $user = User::factory()->create();
    $tokenService = app(McpTokenService::class);

    $expired = $tokenService->createToken(
        user: $user,
        name: 'Expired',
        abilities: [McpToken::ABILITY_READ],
        expiresAt: now()->subMinute(),
    );

    $revoked = $tokenService->createToken(
        user: $user,
        name: 'Revoked',
        abilities: [McpToken::ABILITY_READ],
    );
    $tokenService->revoke($revoked['token']);

    $payload = [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/list',
        'params' => [],
    ];

    $this->postJson('/mcp/purrbudget', $payload)->assertUnauthorized();

    $this->withToken('purr_mcp_invalid_token_value')
        ->postJson('/mcp/purrbudget', $payload)
        ->assertUnauthorized();

    $this->withToken($expired['plain_text_token'])
        ->postJson('/mcp/purrbudget', $payload)
        ->assertUnauthorized();

    $this->withToken($revoked['plain_text_token'])
        ->postJson('/mcp/purrbudget', $payload)
        ->assertUnauthorized();
});

it('authenticates HTTP MCP requests with Bearer token, updates last_used_at, and enforces read-only tokens', function (): void {
    $user = User::factory()->create(['base_currency' => 'UAH']);
    $account = Account::factory()->for($user)->create([
        'name' => 'Mono Card',
        'currency' => 'UAH',
        'opening_balance' => 1500,
    ]);

    $created = app(McpTokenService::class)->createToken(
        user: $user,
        name: 'Claude Read Only',
        abilities: [McpToken::ABILITY_READ],
    );

    $headers = [
        'Authorization' => 'Bearer '.$created['plain_text_token'],
        'Accept' => 'application/json, text/event-stream',
    ];

    $this->withHeaders($headers)
        ->postJson('/mcp/purrbudget', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-03-26',
                'capabilities' => [],
                'clientInfo' => ['name' => 'PestClient', 'version' => '1.0.0'],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('result.serverInfo.name', 'PurrBudget');

    $this->withHeaders($headers)
        ->postJson('/mcp/purrbudget', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'list_accounts',
                'arguments' => [],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.count', 1)
        ->assertJsonPath('result.structuredContent.accounts.0.name', 'Mono Card');

    expect($created['token']->fresh()->last_used_at)->not->toBeNull();

    // Read-only token must be denied on write tools
    $this->withHeaders($headers)
        ->postJson('/mcp/purrbudget', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => [
                'name' => 'create_transaction',
                'arguments' => [
                    'type' => 'expense',
                    'amount' => 250,
                    'account_id' => $account->getKey(),
                    'note' => 'Coffee',
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('result.isError', true);

    expect(Transaction::query()->where('user_id', $user->getKey())->count())->toBe(0);
});

it('registers all 12 tools, 2 resources, and 2 prompts on PurrBudgetServer', function (): void {
    $user = User::factory()->create();

    PurrBudgetServer::actingAs($user)
        ->tools()
        ->assertRegistered([
            GetFinancialOverviewTool::class,
            ListAccountsTool::class,
            ListTransactionsTool::class,
            GetBudgetsProgressTool::class,
            ListSavingsGoalsTool::class,
            ListCategoriesAndRulesTool::class,
            ListRecurringTransactionsTool::class,
            CreateTransactionTool::class,
            UpdateTransactionTool::class,
            CreateCategoryRuleTool::class,
            ContributeSavingsGoalTool::class,
            UpsertBudgetTool::class,
        ]);

    PurrBudgetServer::actingAs($user)
        ->resources()
        ->assertRegistered([
            ProfileResource::class,
            CurrentMonthSnapshotResource::class,
        ]);

    PurrBudgetServer::actingAs($user)
        ->prompts()
        ->assertRegistered([
            MonthlyFinancialReviewPrompt::class,
            CategorizeUncategorizedPrompt::class,
        ]);
});

it('returns accurate financial overview, accounts, transactions, budgets, goals, categories, rules, and recurring data with strict user isolation', function (): void {
    $user = User::factory()->create([
        'base_currency' => 'UAH',
        'timezone' => 'Europe/Kyiv',
        'locale' => 'uk',
    ]);
    $otherUser = User::factory()->create(['base_currency' => 'UAH']);

    ExchangeRate::query()->create([
        'currency' => 'USD',
        'rate_to_uah' => 40.0,
        'source' => 'monobank',
        'fetched_at' => now(),
    ]);

    $uahAccount = Account::factory()->for($user)->create([
        'name' => 'Main UAH',
        'type' => 'card',
        'currency' => 'UAH',
        'opening_balance' => 10000,
        'sync_source' => 'monobank',
        'sync_token' => 'super-secret-mono-token',
        'balance' => 10000,
    ]);

    $usdAccount = Account::factory()->for($user)->create([
        'name' => 'USD Reserve',
        'type' => 'cash',
        'currency' => 'USD',
        'opening_balance' => 100,
    ]);

    $otherAccount = Account::factory()->for($otherUser)->create([
        'name' => 'Other Secret Account',
        'currency' => 'UAH',
        'opening_balance' => 99999,
    ]);

    $groceries = Category::query()
        ->where('user_id', $user->getKey())
        ->where('system_key', 'expense_groceries')
        ->firstOrFail();

    $salary = Category::query()
        ->where('user_id', $user->getKey())
        ->where('system_key', 'income_salary')
        ->firstOrFail();

    Transaction::factory()->for($user)->create([
        'account_id' => $uahAccount->getKey(),
        'category_id' => $salary->getKey(),
        'type' => 'income',
        'amount' => 30000,
        'note' => 'Monthly Salary',
        'happened_at' => now()->utc(),
    ]);

    Transaction::factory()->for($user)->create([
        'account_id' => $uahAccount->getKey(),
        'category_id' => $groceries->getKey(),
        'type' => 'expense',
        'amount' => 2500,
        'note' => 'Silpo Groceries',
        'happened_at' => now()->utc(),
    ]);

    Transaction::factory()->for($user)->create([
        'account_id' => $uahAccount->getKey(),
        'category_id' => null,
        'type' => 'expense',
        'amount' => 500,
        'note' => 'Unclassified coffee',
        'happened_at' => now()->utc(),
    ]);

    // Technical excluded transaction should not count in cashflow or budgets
    Transaction::factory()->for($user)->create([
        'account_id' => $uahAccount->getKey(),
        'category_id' => $groceries->getKey(),
        'type' => 'expense',
        'amount' => 9000,
        'note' => 'Excluded technical hold',
        'exclude_from_analytics' => true,
        'happened_at' => now()->utc(),
    ]);

    Transaction::factory()->for($otherUser)->create([
        'account_id' => $otherAccount->getKey(),
        'type' => 'expense',
        'amount' => 7777,
        'note' => 'Other User Private Expense',
        'happened_at' => now()->utc(),
    ]);

    Budget::factory()->for($user)->create([
        'category_id' => $groceries->getKey(),
        'amount' => 5000,
        'currency' => 'UAH',
        'month' => null,
        'is_active' => true,
    ]);

    SavingsGoal::factory()->for($user)->create([
        'name' => 'Vacation Fund',
        'target_amount' => 20000,
        'current_amount' => 5000,
        'currency' => 'UAH',
    ]);

    SavingsGoal::factory()->for($user)->create([
        'name' => 'Mono Jar',
        'target_amount' => 10000,
        'current_amount' => 3000,
        'currency' => 'UAH',
        'external_source' => 'monobank_jar',
        'sync_token' => 'secret-jar-token',
    ]);

    CategoryRule::factory()->for($user)->create([
        'category_id' => $groceries->getKey(),
        'transaction_type' => 'expense',
        'match_text' => 'silpo',
        'priority' => 100,
        'is_active' => true,
    ]);

    RecurringTransaction::factory()->for($user)->create([
        'account_id' => $uahAccount->getKey(),
        'category_id' => $groceries->getKey(),
        'name' => 'Internet Bill',
        'type' => 'expense',
        'amount' => 400,
        'frequency' => 'monthly',
        'interval' => 1,
        'next_run_at' => now()->addDays(2)->toDateString(),
        'is_active' => true,
    ]);

    // 1. Overview
    PurrBudgetServer::actingAs($user)
        ->tool(GetFinancialOverviewTool::class, ['period' => 'this_month'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json): AssertableJson => $json
            ->where('base_currency', 'UAH')
            ->where('net_worth.base_amount', 14000)
            ->where('cashflow.income_base', 30000)
            ->where('cashflow.expense_base', 3000)
            ->where('cashflow.net_base', 27000)
            ->where('safe_to_spend.source', 'budgets')
            ->etc());

    // 2. Accounts (isolation + no sync_token leaked)
    PurrBudgetServer::actingAs($user)
        ->tool(ListAccountsTool::class)
        ->assertOk()
        ->assertDontSee(['Other Secret Account', 'super-secret-mono-token'])
        ->assertStructuredContent(fn (AssertableJson $json): AssertableJson => $json
            ->where('count', 2)
            ->where('net_worth_base', 14000)
            ->etc());

    // 3. Transactions (uncategorized + isolation)
    PurrBudgetServer::actingAs($user)
        ->tool(ListTransactionsTool::class, ['uncategorized' => true])
        ->assertOk()
        ->assertDontSee('Other User Private Expense')
        ->assertStructuredContent(fn (AssertableJson $json): AssertableJson => $json
            ->where('total_matched', 1)
            ->where('transactions.0.note', 'Unclassified coffee')
            ->etc());

    // 4. Budgets progress
    PurrBudgetServer::actingAs($user)
        ->tool(GetBudgetsProgressTool::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json): AssertableJson => $json
            ->where('count', 1)
            ->where('budgets.0.spent', 2500)
            ->where('budgets.0.limit', 5000)
            ->where('budgets.0.percentage', 50)
            ->where('budgets.0.status', 'ok')
            ->etc());

    // 5. Savings goals (jar read-only + no sync_token leaked)
    PurrBudgetServer::actingAs($user)
        ->tool(ListSavingsGoalsTool::class)
        ->assertOk()
        ->assertDontSee('secret-jar-token')
        ->assertStructuredContent(fn (AssertableJson $json): AssertableJson => $json
            ->where('count', 2)
            ->etc());

    // 6. Categories & Rules
    PurrBudgetServer::actingAs($user)
        ->tool(ListCategoriesAndRulesTool::class, ['type' => 'expense'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json): AssertableJson => $json
            ->where('rules_count', 1)
            ->where('rules.0.match_text', 'silpo')
            ->etc());

    // 7. Recurring transactions
    PurrBudgetServer::actingAs($user)
        ->tool(ListRecurringTransactionsTool::class, ['days_ahead' => 14])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json): AssertableJson => $json
            ->where('count', 1)
            ->where('recurring_transactions.0.name', 'Internet Bill')
            ->etc());
});

it('executes all 5 write tools with auto-categorization, Monobank locks, and family role enforcement', function (): void {
    $owner = User::factory()->create(['base_currency' => 'UAH']);
    $viewer = User::factory()->create(['base_currency' => 'UAH']);

    $family = Family::query()->create([
        'name' => 'Home',
        'owner_id' => $owner->getKey(),
    ]);

    FamilyMember::query()->create([
        'family_id' => $family->getKey(),
        'user_id' => $owner->getKey(),
        'role' => 'owner',
        'joined_at' => now(),
    ]);

    FamilyMember::query()->create([
        'family_id' => $family->getKey(),
        'user_id' => $viewer->getKey(),
        'role' => 'viewer',
        'joined_at' => now(),
    ]);

    ExchangeRate::query()->create([
        'currency' => 'USD',
        'rate_to_uah' => 40.0,
        'source' => 'monobank',
        'fetched_at' => now(),
    ]);

    $sharedUah = Account::factory()->for($owner)->create([
        'family_id' => $family->getKey(),
        'name' => 'Family UAH',
        'currency' => 'UAH',
        'opening_balance' => 10000,
    ]);

    $usdAccount = Account::factory()->for($owner)->create([
        'name' => 'USD Wallet',
        'currency' => 'USD',
        'opening_balance' => 50,
    ]);

    $groceries = Category::query()->where('user_id', $owner->getKey())->where('system_key', 'expense_groceries')->firstOrFail();
    $cafe = Category::query()->where('user_id', $owner->getKey())->where('system_key', 'expense_cafe')->firstOrFail();

    // 1. Create expense with auto-categorization (Silpo -> expense_groceries)
    PurrBudgetServer::actingAs($owner)
        ->tool(CreateTransactionTool::class, [
            'type' => 'expense',
            'amount' => 450,
            'account_id' => $sharedUah->getKey(),
            'note' => 'Сільпо продукти',
        ])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json): AssertableJson => $json
            ->where('created', true)
            ->where('transaction.amount', 450)
            ->where('transaction.category_id', $groceries->getKey())
            ->etc());

    // Cross-currency transfer (auto-converted via ExchangeRate)
    PurrBudgetServer::actingAs($owner)
        ->tool(CreateTransactionTool::class, [
            'type' => 'transfer',
            'amount' => 4000,
            'account_id' => $sharedUah->getKey(),
            'destination_account_id' => $usdAccount->getKey(),
            'note' => 'Buy USD',
        ])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json): AssertableJson => $json
            ->where('created', true)
            ->where('transaction.destination_amount', 100)
            ->etc());

    // Viewer cannot create transaction on shared family account
    PurrBudgetServer::actingAs($viewer)
        ->tool(CreateTransactionTool::class, [
            'type' => 'expense',
            'amount' => 100,
            'account_id' => $sharedUah->getKey(),
            'note' => 'Unauthorized',
        ])
        ->assertHasErrors();

    // 2. Update Monobank transaction: amount locked, category + exclude_from_analytics allowed
    $monoTx = Transaction::factory()->for($owner)->create([
        'account_id' => $sharedUah->getKey(),
        'category_id' => $groceries->getKey(),
        'type' => 'expense',
        'amount' => 320,
        'external_source' => 'monobank',
        'external_id' => 'mono-tx-1',
        'note' => 'Coffee Roasters',
    ]);

    PurrBudgetServer::actingAs($owner)
        ->tool(UpdateTransactionTool::class, [
            'transaction_id' => $monoTx->getKey(),
            'amount' => 999,
        ])
        ->assertHasErrors();

    PurrBudgetServer::actingAs($owner)
        ->tool(UpdateTransactionTool::class, [
            'transaction_id' => $monoTx->getKey(),
            'category_id' => $cafe->getKey(),
            'exclude_from_analytics' => true,
        ])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json): AssertableJson => $json
            ->where('updated', true)
            ->where('transaction.category_id', $cafe->getKey())
            ->where('transaction.exclude_from_analytics', true)
            ->etc());

    // Viewer cannot update owner's shared transaction
    PurrBudgetServer::actingAs($viewer)
        ->tool(UpdateTransactionTool::class, [
            'transaction_id' => $monoTx->getKey(),
            'note' => 'Hacked',
        ])
        ->assertHasErrors();

    // 3. Create category rule + apply_existing
    $unmatchedTx = Transaction::factory()->for($owner)->create([
        'account_id' => $sharedUah->getKey(),
        'category_id' => null,
        'type' => 'expense',
        'amount' => 180,
        'note' => 'Aroma Kava Latte',
    ]);

    PurrBudgetServer::actingAs($owner)
        ->tool(CreateCategoryRuleTool::class, [
            'category_id' => $cafe->getKey(),
            'match_text' => 'aroma kava',
            'apply_existing' => true,
        ])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json): AssertableJson => $json
            ->where('created', true)
            ->where('updated_transactions_count', 1)
            ->etc());

    expect($unmatchedTx->fresh()->category_id)->toBe($cafe->getKey());

    // 4. Contribute savings goal (manual allowed, Monobank jar rejected, viewer blocked)
    $manualGoal = SavingsGoal::factory()->for($owner)->create([
        'family_id' => $family->getKey(),
        'name' => 'Emergency Fund',
        'target_amount' => 1000,
        'current_amount' => 400,
        'currency' => 'UAH',
    ]);

    $monoJar = SavingsGoal::factory()->for($owner)->create([
        'name' => 'Mono Jar',
        'target_amount' => 5000,
        'current_amount' => 1000,
        'currency' => 'UAH',
        'external_source' => 'monobank_jar',
    ]);

    PurrBudgetServer::actingAs($owner)
        ->tool(ContributeSavingsGoalTool::class, [
            'goal_id' => $manualGoal->getKey(),
            'amount' => 600,
        ])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json): AssertableJson => $json
            ->where('contributed', true)
            ->where('goal.current_amount', 1000)
            ->where('goal.is_completed', true)
            ->etc());

    PurrBudgetServer::actingAs($owner)
        ->tool(ContributeSavingsGoalTool::class, [
            'goal_id' => $monoJar->getKey(),
            'amount' => 200,
        ])
        ->assertHasErrors();

    PurrBudgetServer::actingAs($viewer)
        ->tool(ContributeSavingsGoalTool::class, [
            'goal_id' => $manualGoal->getKey(),
            'amount' => 100,
        ])
        ->assertHasErrors();

    // 5. Upsert budget (create then update, viewer blocked from shared budget)
    PurrBudgetServer::actingAs($owner)
        ->tool(UpsertBudgetTool::class, [
            'category_id' => $groceries->getKey(),
            'amount' => 8000,
            'currency' => 'UAH',
            'share_with_family' => true,
        ])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json): AssertableJson => $json
            ->where('action', 'created')
            ->where('budget.amount', 8000)
            ->where('budget.is_family_shared', true)
            ->etc());

    PurrBudgetServer::actingAs($owner)
        ->tool(UpsertBudgetTool::class, [
            'category_id' => $groceries->getKey(),
            'amount' => 9500,
            'currency' => 'UAH',
            'share_with_family' => true,
        ])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json): AssertableJson => $json
            ->where('action', 'updated')
            ->where('budget.amount', 9500)
            ->etc());

    PurrBudgetServer::actingAs($viewer)
        ->tool(UpsertBudgetTool::class, [
            'category_id' => $groceries->getKey(),
            'amount' => 12000,
            'currency' => 'UAH',
            'share_with_family' => true,
        ])
        ->assertHasErrors();
});

it('serves MCP resources and prompts for the authenticated user', function (): void {
    $user = User::factory()->create([
        'name' => 'Ihor',
        'base_currency' => 'UAH',
        'locale' => 'uk',
        'timezone' => 'Europe/Kyiv',
    ]);

    Account::factory()->for($user)->create([
        'name' => 'Card UAH',
        'currency' => 'UAH',
        'opening_balance' => 5000,
    ]);

    PurrBudgetServer::actingAs($user)
        ->resource(ProfileResource::class)
        ->assertOk()
        ->assertSee(['"name": "Ihor"', '"base_currency": "UAH"', '"timezone": "Europe/Kyiv"']);

    PurrBudgetServer::actingAs($user)
        ->resource(CurrentMonthSnapshotResource::class)
        ->assertOk()
        ->assertSee(['"Card UAH"', '"base_currency": "UAH"', '"safe_to_spend"']);

    PurrBudgetServer::actingAs($user)
        ->prompt(MonthlyFinancialReviewPrompt::class, ['month' => '2026-12'])
        ->assertOk()
        ->assertSee(['2026-12', 'Ukrainian', 'get_financial_overview']);

    PurrBudgetServer::actingAs($user)
        ->prompt(CategorizeUncategorizedPrompt::class, ['period' => 'last_30_days'])
        ->assertOk()
        ->assertSee(['last_30_days', 'create_category_rule']);
});

it('creates and revokes MCP tokens from EditProfile and cleans them up on account deletion', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user);

    $component = Livewire::test(EditProfile::class)
        ->callAction(TestAction::make('createMcpToken')->schemaComponent('mcp_access'), [
            'name' => 'Antigravity Agent',
            'access_level' => 'read_write',
        ])
        ->assertHasNoActionErrors();

    $token = McpToken::query()->where('user_id', $user->getKey())->first();

    expect($token)->not->toBeNull()
        ->and($token->name)->toBe('Antigravity Agent')
        ->and($token->canRead())->toBeTrue()
        ->and($token->canWrite())->toBeTrue();

    $plainToken = $component->get('freshMcpToken');
    expect($plainToken)->toStartWith(McpTokenService::TOKEN_PREFIX)
        ->and($token->token_hash)->toBe(hash('sha256', (string) $plainToken));

    $component->call('revokeMcpToken', $token->getKey());

    expect(McpToken::query()->whereKey($token->getKey())->exists())->toBeFalse();

    // Ensure DeleteUserAccountService cleans up remaining tokens
    app(McpTokenService::class)->createToken($user, 'Temp Token', [McpToken::ABILITY_READ]);
    expect(McpToken::query()->where('user_id', $user->getKey())->count())->toBe(1);

    app(DeleteUserAccountService::class)->delete($user);

    expect(McpToken::query()->where('user_id', $user->getKey())->count())->toBe(0);
});
