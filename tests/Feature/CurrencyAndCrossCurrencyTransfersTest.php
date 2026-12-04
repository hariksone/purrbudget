<?php

use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Resources\Transactions\Pages\CreateTransaction;
use App\Models\Account;
use App\Models\ExchangeRate;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Currency\CurrencyExchangeService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('currency sync command fetches monobank rates converts accurately and is scheduled every six hours', function () {
    Http::fake([
        'https://api.monobank.ua/bank/currency' => Http::response([
            [
                'currencyCodeA' => 840,
                'currencyCodeB' => 980,
                'date' => 1_700_000_000,
                'rateBuy' => 40.0,
                'rateSell' => 42.0,
            ],
            [
                'currencyCodeA' => 978,
                'currencyCodeB' => 980,
                'date' => 1_700_000_000,
                'rateBuy' => 44.0,
                'rateSell' => 46.0,
            ],
            [
                'currencyCodeA' => 985,
                'currencyCodeB' => 980,
                'date' => 1_700_000_000,
                'rateCross' => 10.25,
            ],
            // Non-UAH cross pair is ignored
            [
                'currencyCodeA' => 978,
                'currencyCodeB' => 840,
                'date' => 1_700_000_000,
                'rateBuy' => 1.08,
                'rateSell' => 1.10,
            ],
        ]),
    ]);

    $this->artisan('currency:sync-rates')
        ->expectsOutput('Synchronized 3 exchange rates.')
        ->assertSuccessful();

    expect(ExchangeRate::query()->where('currency', 'USD')->value('rate_to_uah'))->toEqual(41.0)
        ->and(ExchangeRate::query()->where('currency', 'EUR')->value('rate_to_uah'))->toEqual(45.0)
        ->and(ExchangeRate::query()->where('currency', 'PLN')->value('rate_to_uah'))->toEqual(10.25);

    $service = app(CurrencyExchangeService::class);

    expect($service->convert(100, 'USD', 'UAH'))->toBe(4100.0)
        ->and($service->convert(4500, 'UAH', 'EUR'))->toBe(100.0)
        ->and($service->convert(45, 'USD', 'EUR'))->toBe(41.0)
        ->and($service->convert(100, 'GBP', 'UAH'))->toBeNull();

    $event = collect(app(Schedule::class)->events())
        ->first(fn ($scheduledEvent): bool => str_contains($scheduledEvent->command, 'currency:sync-rates'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 */6 * * *');
});

test('user can change preferred base currency on profile page', function () {
    $user = User::factory()->create([
        'base_currency' => 'UAH',
    ]);

    $this->actingAs($user)
        ->get('/profile')
        ->assertSuccessful();

    Livewire::test(EditProfile::class)
        ->fillForm([
            'name' => $user->name,
            'email' => $user->email,
            'base_currency' => 'USD',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($user->fresh()->preferredBaseCurrency())->toBe('USD');
});

test('cross-currency transfer requires destination amount and recalculates both account balances accurately', function () {
    $user = User::factory()->create();

    $uahAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'UAH Card',
        'currency' => 'UAH',
        'opening_balance' => 10000,
        'balance' => 10000,
    ]);
    $usdAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'USD Card',
        'currency' => 'USD',
        'opening_balance' => 100,
        'balance' => 100,
    ]);

    $this->actingAs($user);

    Livewire::test(CreateTransaction::class)
        ->fillForm([
            'type' => 'transfer',
            'account_id' => $uahAccount->id,
            'transfer_destination_account_id' => $usdAccount->id,
            'amount' => 4100,
            'destination_amount' => null,
            'happened_at' => now()->toDateTimeString(),
        ])
        ->call('create')
        ->assertHasFormErrors(['destination_amount' => 'required']);

    Livewire::test(CreateTransaction::class)
        ->fillForm([
            'type' => 'transfer',
            'account_id' => $uahAccount->id,
            'transfer_destination_account_id' => $usdAccount->id,
            'amount' => 4100,
            'destination_amount' => 100,
            'happened_at' => now()->toDateTimeString(),
            'note' => 'Currency exchange',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $transfer = Transaction::query()->where('note', 'Currency exchange')->firstOrFail();

    expect((float) $uahAccount->fresh()->balance)->toBe(5900.0)
        ->and((float) $usdAccount->fresh()->balance)->toBe(200.0)
        ->and((float) $transfer->destination_amount)->toBe(100.0);

    $this->actingAs($user)
        ->get('/transactions')
        ->assertSuccessful()
        ->assertSee('+100.00 USD');

    $transfer->delete();

    expect((float) $uahAccount->fresh()->balance)->toBe(10000.0)
        ->and((float) $usdAccount->fresh()->balance)->toBe(100.0);
});
