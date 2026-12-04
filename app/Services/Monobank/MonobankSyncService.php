<?php

namespace App\Services\Monobank;

use App\Models\Account;
use App\Models\Transaction;
use App\Services\Categories\UserCategoryService;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use Illuminate\Support\Number;
use RuntimeException;

class MonobankSyncService
{
    public function __construct(
        private readonly MonobankClient $monobankClient,
        private readonly UserCategoryService $userCategoryService,
    ) {}

    /**
     * @return array<string, string>
     */
    public function getAccountOptions(string $token): array
    {
        return collect($this->monobankClient->clientInfo($token)['accounts'] ?? [])
            ->filter(fn (mixed $account): bool => is_array($account) && filled($account['id'] ?? null))
            ->mapWithKeys(fn (array $account): array => [
                $account['id'] => $this->formatMonobankAccountOption($account),
            ])
            ->all();
    }

    /**
     * @return array{account: Account, imported_count: int}
     */
    public function importAccount(string $token, string $monobankAccountId, ?int $userId = null): array
    {
        if (blank($userId)) {
            throw new RuntimeException('User is required for Monobank import.');
        }

        $this->userCategoryService->ensureDefaultCategories($userId);

        $clientInfo = $this->monobankClient->clientInfo($token);
        $monobankAccount = collect($clientInfo['accounts'] ?? [])->firstWhere('id', $monobankAccountId);

        if (! is_array($monobankAccount)) {
            throw new RuntimeException('Selected Monobank account was not found.');
        }

        $account = Account::query()->firstOrNew([
            'user_id' => $userId,
            'sync_source' => 'monobank',
            'external_account_id' => $monobankAccount['id'],
        ]);

        if (! $account->exists || blank($account->name)) {
            $account->name = $this->formatMonobankAccountName($monobankAccount);
        }

        if (! $account->exists || blank($account->type)) {
            $account->type = 'card';
        }

        $account->forceFill([
            'currency' => $this->mapCurrencyCodeToIso((int) ($monobankAccount['currencyCode'] ?? 980)),
            'opening_balance' => 0,
            'balance' => $this->resolveEffectiveBalance($monobankAccount),
            'credit_limit' => $this->resolveCreditLimit($monobankAccount),
            'sync_token' => $token,
            'sync_meta' => $this->extractSyncMeta($monobankAccount),
        ])->save();

        $importedCount = $this->syncAccount($account, null, $userId, $monobankAccount);

        return [
            'account' => $account->fresh(),
            'imported_count' => $importedCount,
        ];
    }

    public function syncAccount(Account $account, ?Carbon $importFrom = null, ?int $userId = null, ?array $monobankAccount = null): int
    {
        if ($account->sync_source !== 'monobank' || blank($account->sync_token) || blank($account->external_account_id)) {
            throw new RuntimeException('Account is not configured for Monobank sync.');
        }

        $userId ??= $account->user_id;

        if (blank($userId)) {
            throw new RuntimeException('Account owner is required for Monobank sync.');
        }

        try {
            if ($monobankAccount === null) {
                $clientInfo = $this->monobankClient->clientInfo($account->sync_token);
                $monobankAccount = collect($clientInfo['accounts'] ?? [])->firstWhere('id', $account->external_account_id);
            }

            if (is_array($monobankAccount)) {
                $this->refreshAccountSnapshot($account, $monobankAccount);
            }

            $importFrom ??= $this->resolveImportFrom($account);

            $statements = $this->monobankClient->statement(
                $account->sync_token,
                $account->external_account_id,
                $importFrom->copy()->startOfDay()->timestamp,
                now()->timestamp,
            );

            $categoriesByKey = $this->userCategoryService->systemCategoriesByKey($userId);

            $validStatements = collect($statements)
                ->filter(fn (mixed $item): bool => is_array($item) && isset($item['id'], $item['time'], $item['amount']))
                ->values();

            $statementIds = $validStatements
                ->map(fn (array $item): string => (string) $item['id'])
                ->unique()
                ->values()
                ->all();

            $existingTransactions = $statementIds === []
                ? collect()
                : Transaction::query()
                    ->where('user_id', $userId)
                    ->where('external_source', 'monobank')
                    ->whereIn('external_id', $statementIds)
                    ->get()
                    ->keyBy('external_id');

            $importedCount = 0;

            foreach ($validStatements as $statementItem) {
                $externalId = (string) $statementItem['id'];
                $existingTransaction = $existingTransactions->get($externalId);

                $bankAttributes = [
                    'account_id' => $account->getKey(),
                    'type' => ((int) $statementItem['amount']) >= 0 ? 'income' : 'expense',
                    'amount' => abs(((int) $statementItem['amount']) / 100),
                    'happened_at' => Carbon::createFromTimestamp((int) $statementItem['time']),
                    'external_payload' => $statementItem,
                ];

                if ($existingTransaction instanceof Transaction) {
                    if ($existingTransaction->category_id === null) {
                        $category = $this->userCategoryService->matchMonobankCategory($userId, $statementItem, $categoriesByKey);
                        $bankAttributes['category_id'] = $category?->getKey();
                    }

                    $existingTransaction->fill($bankAttributes)->save();

                    continue;
                }

                $category = $this->userCategoryService->matchMonobankCategory($userId, $statementItem, $categoriesByKey);

                $transaction = Transaction::query()->create([
                    ...$bankAttributes,
                    'user_id' => $userId,
                    'external_source' => 'monobank',
                    'external_id' => $externalId,
                    'category_id' => $category?->getKey(),
                    'created_by' => $userId,
                    'note' => trim(
                        implode(' | ', array_filter([
                            $statementItem['description'] ?? null,
                            $statementItem['comment'] ?? null,
                            $statementItem['counterName'] ?? null,
                        ])),
                    ),
                ]);

                $existingTransactions->put($externalId, $transaction);
                $importedCount++;
            }

            $account->forceFill([
                'last_synced_at' => now(),
                'sync_failed_at' => null,
            ])->save();

            return $importedCount;
        } catch (ConnectionException|RequestException $exception) {
            $account->forceFill([
                'sync_failed_at' => now(),
            ])->save();

            throw $exception;
        }
    }

    private function resolveImportFrom(Account $account): Carbon
    {
        $latestTransactionDate = $account->transactions()
            ->where('external_source', 'monobank')
            ->latest('happened_at')
            ->value('happened_at');

        if ($latestTransactionDate) {
            return Carbon::parse($latestTransactionDate);
        }

        return now()->subDays(30)->startOfDay();
    }

    private function formatMonobankAccountOption(array $account): string
    {
        $maskedPan = collect($account['maskedPan'] ?? [])->implode(', ');
        $currency = $this->mapCurrencyCodeToIso((int) ($account['currencyCode'] ?? 980));
        $balance = Number::format(((int) ($account['balance'] ?? 0)) / 100, 2);
        $creditLimit = $this->resolveCreditLimit($account);

        $details = [
            $maskedPan ?: ($account['iban'] ?? null),
            strtoupper((string) ($account['type'] ?? 'card')),
            "{$balance} {$currency}",
        ];

        if ($creditLimit > 0) {
            $details[] = __('budget.accounts.credit_limit_short', [
                'amount' => Number::format($creditLimit, 2),
                'currency' => $currency,
            ]);
        }

        return trim(implode(' · ', array_filter($details)));
    }

    private function formatMonobankAccountName(array $account): string
    {
        $maskedPan = collect($account['maskedPan'] ?? [])->first();

        return $maskedPan
            ? "Mono {$maskedPan}"
            : 'Mono account';
    }

    private function mapCurrencyCodeToIso(int $currencyCode): string
    {
        return match ($currencyCode) {
            840 => 'USD',
            978 => 'EUR',
            980 => 'UAH',
            default => (string) $currencyCode,
        };
    }

    private function refreshAccountSnapshot(Account $account, array $monobankAccount): void
    {
        $attributes = [
            'currency' => $this->mapCurrencyCodeToIso((int) ($monobankAccount['currencyCode'] ?? 980)),
            'opening_balance' => 0,
            'balance' => $this->resolveEffectiveBalance($monobankAccount),
            'credit_limit' => $this->resolveCreditLimit($monobankAccount),
            'sync_meta' => $this->extractSyncMeta($monobankAccount),
        ];

        if (blank($account->name)) {
            $attributes['name'] = $this->formatMonobankAccountName($monobankAccount);
        }

        $account->forceFill($attributes)->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function extractSyncMeta(array $monobankAccount): array
    {
        return Arr::only($monobankAccount, [
            'id',
            'sendId',
            'balance',
            'creditLimit',
            'type',
            'currencyCode',
            'cashbackType',
            'maskedPan',
            'iban',
        ]);
    }

    private function resolveApiBalance(array $monobankAccount): float
    {
        return round(((int) ($monobankAccount['balance'] ?? 0)) / 100, 2);
    }

    private function resolveEffectiveBalance(array $monobankAccount): float
    {
        return round($this->resolveApiBalance($monobankAccount) - $this->resolveCreditLimit($monobankAccount), 2);
    }

    private function resolveCreditLimit(array $monobankAccount): float
    {
        return round(((int) ($monobankAccount['creditLimit'] ?? 0)) / 100, 2);
    }
}
