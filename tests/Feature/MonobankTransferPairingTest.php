<?php

use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Monobank\MonobankSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

test('monobank sync pairs internal transfers between own accounts regardless of sync order and stays idempotent', function () {
    $timestamp = 1_700_000_000;

    Http::fake([
        'https://api.monobank.ua/personal/client-info' => Http::response([
            'name' => 'Іван',
            'accounts' => [
                [
                    'id' => 'mono-black',
                    'balance' => 100000,
                    'creditLimit' => 0,
                    'type' => 'black',
                    'currencyCode' => 980,
                    'maskedPan' => ['537541******1111'],
                ],
                [
                    'id' => 'mono-white',
                    'balance' => 200000,
                    'creditLimit' => 0,
                    'type' => 'white',
                    'currencyCode' => 980,
                    'maskedPan' => ['537541******2222'],
                ],
            ],
        ]),
        'https://api.monobank.ua/personal/statement/mono-black/*' => Http::response([
            [
                'id' => 'mono-out-1',
                'time' => $timestamp,
                'amount' => -50000,
                'mcc' => 4829,
                'description' => 'Переказ на білу картку',
            ],
            [
                'id' => 'mono-in-reverse-1',
                'time' => $timestamp + 3600,
                'amount' => 30000,
                'mcc' => 4829,
                'description' => 'Переказ з білої картки',
            ],
        ]),
        'https://api.monobank.ua/personal/statement/mono-white/*' => Http::response([
            [
                'id' => 'mono-in-1',
                'time' => $timestamp + 15,
                'amount' => 50000,
                'mcc' => 4829,
                'description' => 'З чорної картки',
            ],
            [
                'id' => 'mono-out-reverse-1',
                'time' => $timestamp + 3590,
                'amount' => -30000,
                'mcc' => 4829,
                'description' => 'На чорну картку',
            ],
        ]),
    ]);

    $user = User::factory()->create();

    $blackAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Mono Black',
        'currency' => 'UAH',
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-black',
        'sync_token' => 'mono-token-pair',
    ]);

    $whiteAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Mono White',
        'currency' => 'UAH',
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-white',
        'sync_token' => 'mono-token-pair',
    ]);

    $syncService = app(MonobankSyncService::class);

    $firstImported = $syncService->syncAccount($blackAccount, now()->subDays(5), $user->id);
    expect($firstImported)->toBe(2)
        ->and(Transaction::query()->where('user_id', $user->id)->count())->toBe(2);

    $secondImported = $syncService->syncAccount($whiteAccount, now()->subDays(5), $user->id);
    expect($secondImported)->toBe(0)
        ->and(Transaction::query()->where('user_id', $user->id)->count())->toBe(2);

    $blackToWhite = Transaction::query()->where('external_id', 'mono-out-1')->firstOrFail();
    $whiteToBlack = Transaction::query()->where('external_id', 'mono-out-reverse-1')->firstOrFail();

    expect($blackToWhite->type)->toBe('transfer')
        ->and($blackToWhite->account_id)->toBe($blackAccount->id)
        ->and($blackToWhite->transfer_destination_account_id)->toBe($whiteAccount->id)
        ->and($blackToWhite->category_id)->toBeNull()
        ->and($blackToWhite->paired_external_id)->toBe('mono-in-1')
        ->and((float) $blackToWhite->amount)->toBe(500.0);

    expect($whiteToBlack->type)->toBe('transfer')
        ->and($whiteToBlack->account_id)->toBe($whiteAccount->id)
        ->and($whiteToBlack->transfer_destination_account_id)->toBe($blackAccount->id)
        ->and($whiteToBlack->category_id)->toBeNull()
        ->and($whiteToBlack->paired_external_id)->toBe('mono-in-reverse-1')
        ->and((float) $whiteToBlack->amount)->toBe(300.0);

    // Repeated syncs of both accounts must remain idempotent and keep transfer types intact
    expect($syncService->syncAccount($blackAccount->fresh(), now()->subDays(5), $user->id))->toBe(0)
        ->and($syncService->syncAccount($whiteAccount->fresh(), now()->subDays(5), $user->id))->toBe(0)
        ->and(Transaction::query()->where('user_id', $user->id)->count())->toBe(2)
        ->and($blackToWhite->fresh()->type)->toBe('transfer')
        ->and($whiteToBlack->fresh()->type)->toBe('transfer');
});

test('monobank sync does not pair transactions with different currencies or outside the matching time window', function () {
    $timestamp = 1_700_010_000;

    Http::fake([
        'https://api.monobank.ua/personal/client-info' => Http::response([
            'name' => 'Іван',
            'accounts' => [
                [
                    'id' => 'mono-uah',
                    'balance' => 100000,
                    'creditLimit' => 0,
                    'type' => 'black',
                    'currencyCode' => 980,
                    'maskedPan' => ['537541******3333'],
                ],
                [
                    'id' => 'mono-usd',
                    'balance' => 10000,
                    'creditLimit' => 0,
                    'type' => 'black',
                    'currencyCode' => 840,
                    'maskedPan' => ['537541******4444'],
                ],
                [
                    'id' => 'mono-uah-2',
                    'balance' => 50000,
                    'creditLimit' => 0,
                    'type' => 'white',
                    'currencyCode' => 980,
                    'maskedPan' => ['537541******5555'],
                ],
            ],
        ]),
        'https://api.monobank.ua/personal/statement/mono-uah/*' => Http::response([
            [
                'id' => 'uah-out-1',
                'time' => $timestamp,
                'amount' => -10000,
                'mcc' => 4829,
                'description' => 'Transfer out',
            ],
        ]),
        'https://api.monobank.ua/personal/statement/mono-usd/*' => Http::response([
            [
                'id' => 'usd-in-1',
                'time' => $timestamp + 5,
                'amount' => 10000,
                'mcc' => 4829,
                'description' => 'USD deposit',
            ],
        ]),
        'https://api.monobank.ua/personal/statement/mono-uah-2/*' => Http::response([
            [
                'id' => 'uah-in-late',
                'time' => $timestamp + 3600,
                'amount' => 10000,
                'mcc' => 4829,
                'description' => 'Unrelated later income',
            ],
        ]),
    ]);

    $user = User::factory()->create();

    $uahAccount = Account::factory()->create([
        'user_id' => $user->id,
        'currency' => 'UAH',
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-uah',
        'sync_token' => 'mono-token-nonpair',
    ]);
    $usdAccount = Account::factory()->create([
        'user_id' => $user->id,
        'currency' => 'USD',
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-usd',
        'sync_token' => 'mono-token-nonpair',
    ]);
    $secondUahAccount = Account::factory()->create([
        'user_id' => $user->id,
        'currency' => 'UAH',
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-uah-2',
        'sync_token' => 'mono-token-nonpair',
    ]);

    $syncService = app(MonobankSyncService::class);
    $syncService->syncAccount($uahAccount, now()->subDays(5), $user->id);
    $syncService->syncAccount($usdAccount, now()->subDays(5), $user->id);
    $syncService->syncAccount($secondUahAccount, now()->subDays(5), $user->id);

    expect(Transaction::query()->where('user_id', $user->id)->where('type', 'transfer')->count())->toBe(0)
        ->and(Transaction::query()->where('user_id', $user->id)->count())->toBe(3);
});
