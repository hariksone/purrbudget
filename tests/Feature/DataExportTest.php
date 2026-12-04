<?php

use App\Filament\Resources\Transactions\Pages\ManageTransactions;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Filament\Actions\Action;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('CSV export action opens outside Filament SPA navigation', function () {
    $page = new class extends ManageTransactions
    {
        /** @return array<Action> */
        public function headerActions(): array
        {
            return $this->getHeaderActions();
        }
    };

    $exportAction = collect($page->headerActions())
        ->first(fn (Action $action): bool => $action->getName() === 'exportCsv');

    expect($exportAction)->toBeInstanceOf(Action::class)
        ->and($exportAction->shouldOpenUrlInNewTab())->toBeTrue();
});

test('users can download their transactions as an Excel-compatible CSV', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Main card',
        'currency' => 'EUR',
    ]);
    $category = Category::factory()->create([
        'user_id' => $user->id,
        'name' => 'Groceries',
    ]);

    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => $category->id,
        'created_by' => $user->id,
        'type' => 'expense',
        'amount' => 45.6,
        'note' => '=SUM(A1:A2)',
        'happened_at' => '2026-12-04 14:30:00',
    ]);
    Transaction::factory()->create([
        'user_id' => $otherUser->id,
        'created_by' => $otherUser->id,
        'note' => 'Private transaction',
    ]);

    $response = $this->actingAs($user)->get(route('exports.transactions.csv'));

    $response->assertDownload();

    expect($response->headers->get('content-type'))->toContain('text/csv');

    $content = $response->streamedContent();

    expect($content)
        ->toContain("\xEF\xBB\xBF")
        ->toContain('2026-12-04')
        ->toContain('16:30')
        ->toContain('45.60')
        ->toContain('EUR')
        ->toContain('Main card')
        ->toContain('Groceries')
        ->toContain("'=SUM(A1:A2)")
        ->not->toContain('Private transaction');
});

test('guests cannot download exports', function () {
    $this->get(route('exports.transactions.csv'))->assertRedirect('/login');
});
