<?php

use App\Services\Monobank\MonobankClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

test('it fetches client info from monobank', function () {
    Http::fake([
        'https://api.monobank.ua/personal/client-info' => Http::response([
            'name' => 'Іван',
            'accounts' => [
                [
                    'id' => 'mono-account-1',
                    'maskedPan' => ['537541******1234'],
                ],
            ],
        ]),
    ]);

    $response = app(MonobankClient::class)->clientInfo('test-token');

    expect($response['accounts'][0]['id'])->toBe('mono-account-1');
});

test('it reuses recently fetched client info for the same token', function () {
    Http::fake([
        'https://api.monobank.ua/personal/client-info' => Http::response([
            'accounts' => [
                [
                    'id' => 'mono-account-1',
                ],
            ],
        ]),
    ]);

    $client = app(MonobankClient::class);

    $firstResponse = $client->clientInfo('cached-token');
    $secondResponse = $client->clientInfo('cached-token');

    expect($secondResponse)->toBe($firstResponse);

    Http::assertSentCount(1);
});

test('it fetches statement items from monobank', function () {
    Http::fake([
        'https://api.monobank.ua/personal/statement/mono-account-1/*' => Http::response([
            [
                'id' => 'statement-1',
                'time' => 1_700_000_000,
                'amount' => -15000,
            ],
        ]),
    ]);

    $response = app(MonobankClient::class)->statement('test-token', 'mono-account-1', 1_699_000_000, 1_700_000_000);

    expect($response)
        ->toHaveCount(1)
        ->and($response[0]['id'])->toBe('statement-1');
});
