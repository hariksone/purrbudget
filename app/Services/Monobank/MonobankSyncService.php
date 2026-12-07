<?php

namespace App\Services\Monobank;

use App\Models\Account;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Categories\CategoryRuleMatcher;
use App\Services\Categories\UserCategoryService;
use App\Services\Reports\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use RuntimeException;
use Throwable;

class MonobankSyncService
{
    private const TRANSFER_PAIR_WINDOW_SECONDS = 300;

    public function __construct(
        private readonly MonobankClient $monobankClient,
        private readonly UserCategoryService $userCategoryService,
        private readonly CategoryRuleMatcher $categoryRuleMatcher,
        private readonly NotificationDispatchService $notificationDispatchService,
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
     * @return array<string, string>
     */
    public function getJarOptions(string $token): array
    {
        return collect($this->monobankClient->clientInfo($token)['jars'] ?? [])
            ->filter(fn (mixed $jar): bool => is_array($jar) && filled($jar['id'] ?? null))
            ->mapWithKeys(fn (array $jar): array => [
                (string) $jar['id'] => $this->formatMonobankJarOption($jar),
            ])
            ->all();
    }

    public function importJar(string $token, string $jarId, ?int $userId = null): SavingsGoal
    {
        if (blank($userId)) {
            throw new RuntimeException('User is required for Monobank jar import.');
        }

        $clientInfo = $this->monobankClient->clientInfo($token);
        $jar = collect($clientInfo['jars'] ?? [])->firstWhere('id', $jarId);

        if (! is_array($jar)) {
            throw new RuntimeException('Selected Monobank jar was not found.');
        }

        $goal = SavingsGoal::query()->firstOrNew([
            'user_id' => $userId,
            'external_source' => 'monobank_jar',
            'external_id' => (string) $jar['id'],
        ]);

        $this->applyJarSnapshot($goal, $jar, $token);
        $this->tryRegisterWebhook($userId, $token);

        return $goal->fresh();
    }

    public function syncJar(SavingsGoal $goal): SavingsGoal
    {
        if ($goal->external_source !== 'monobank_jar' || blank($goal->sync_token) || blank($goal->external_id)) {
            throw new RuntimeException('Savings goal is not configured for Monobank jar sync.');
        }

        $clientInfo = $this->monobankClient->clientInfo($goal->sync_token);
        $jar = collect($clientInfo['jars'] ?? [])->firstWhere('id', $goal->external_id);

        if (! is_array($jar)) {
            throw new RuntimeException('Monobank jar was not found in client info.');
        }

        $this->applyJarSnapshot($goal, $jar);

        return $goal->fresh();
    }

    /**
     * Sync multiple Monobank jars that share a single API token in one client-info request.
     *
     * @param  Collection<int, SavingsGoal>  $goals
     */
    public function syncJarsByToken(string $token, Collection $goals): int
    {
        if (blank($token) || $goals->isEmpty()) {
            return 0;
        }

        $clientInfo = $this->monobankClient->clientInfo($token);
        $jarsById = collect($clientInfo['jars'] ?? [])
            ->filter(fn (mixed $jar): bool => is_array($jar) && filled($jar['id'] ?? null))
            ->keyBy(fn (array $jar): string => (string) $jar['id']);

        $syncedCount = 0;

        foreach ($goals as $goal) {
            if ($goal->external_source !== 'monobank_jar' || blank($goal->external_id)) {
                continue;
            }

            $jar = $jarsById->get((string) $goal->external_id);

            if (! is_array($jar)) {
                continue;
            }

            $this->applyJarSnapshot($goal, $jar);
            $syncedCount++;
        }

        return $syncedCount;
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
        $this->tryRegisterWebhook($userId, $token);

        return [
            'account' => $account->fresh(),
            'imported_count' => $importedCount,
        ];
    }

    public function webhookUrlForUser(User $user, ?string $baseUrl = null): ?string
    {
        $resolvedBaseUrl = rtrim(trim((string) ($baseUrl ?: config('app.url'))), '/');
        $parsed = parse_url($resolvedBaseUrl);

        if (! is_array($parsed)) {
            return null;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower((string) ($parsed['host'] ?? ''));

        if ($scheme !== 'https' || $host === '') {
            return null;
        }

        if (
            $baseUrl === null
            && ($host === 'localhost' || $host === '127.0.0.1' || str_ends_with($host, '.test') || str_ends_with($host, '.local'))
        ) {
            return null;
        }

        $webhookToken = $user->ensureMonobankWebhookToken();

        return "{$resolvedBaseUrl}/webhooks/monobank/{$webhookToken}";
    }

    public function registerWebhookForUser(User $user, string $token, ?string $baseUrl = null): ?string
    {
        $webhookUrl = $this->webhookUrlForUser($user, $baseUrl);

        if ($webhookUrl === null) {
            return null;
        }

        $this->monobankClient->setWebhook($token, $webhookUrl);

        return $webhookUrl;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handleWebhook(User $user, array $payload): bool
    {
        if (($payload['type'] ?? null) !== 'StatementItem') {
            return false;
        }

        $data = $payload['data'] ?? null;

        if (! is_array($data)) {
            return false;
        }

        $externalAccountId = trim((string) ($data['account'] ?? ''));
        $statementItem = $data['statementItem'] ?? null;

        if ($externalAccountId === '' || ! is_array($statementItem) || ! isset($statementItem['id'], $statementItem['time'], $statementItem['amount'])) {
            return false;
        }

        $account = Account::query()
            ->where('user_id', $user->getKey())
            ->where('sync_source', 'monobank')
            ->where('external_account_id', $externalAccountId)
            ->first();

        if ($account instanceof Account) {
            $result = $this->processStatements($account, (int) $user->getKey(), [$statementItem]);

            $accountAttributes = [
                'last_synced_at' => now(),
                'sync_failed_at' => null,
            ];

            if (isset($statementItem['balance']) && is_numeric($statementItem['balance'])) {
                $apiBalance = round(((int) $statementItem['balance']) / 100, 2);
                $accountAttributes['balance'] = round($apiBalance - (float) $account->credit_limit, 2);
            }

            $account->forceFill($accountAttributes)->save();

            foreach ($result['created_transactions'] as $createdTransaction) {
                $createdTransaction->setRelation('account', $account);
                $this->notificationDispatchService->notifyMonobankTransaction($createdTransaction);
                $this->notificationDispatchService->notifyBudgetAlertForTransaction($createdTransaction);
            }

            return true;
        }

        $jarGoal = SavingsGoal::query()
            ->where('user_id', $user->getKey())
            ->where('external_source', 'monobank_jar')
            ->where('external_id', $externalAccountId)
            ->first();

        if ($jarGoal instanceof SavingsGoal && isset($statementItem['balance']) && is_numeric($statementItem['balance'])) {
            $currentAmount = round(((int) $statementItem['balance']) / 100, 2);
            $targetAmount = (float) $jarGoal->target_amount;

            $jarGoal->forceFill([
                'current_amount' => $currentAmount,
                'is_completed' => $targetAmount > 0 && $currentAmount >= $targetAmount,
                'last_synced_at' => now(),
            ])->save();

            return true;
        }

        return false;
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

            $result = $this->processStatements($account, $userId, $statements);

            $account->forceFill([
                'last_synced_at' => now(),
                'sync_failed_at' => null,
            ])->save();

            return $result['imported_count'];
        } catch (ConnectionException|RequestException $exception) {
            $account->forceFill([
                'sync_failed_at' => now(),
            ])->save();

            throw $exception;
        }
    }

    /**
     * @param  iterable<int, mixed>  $statements
     * @return array{imported_count: int, created_transactions: list<Transaction>}
     */
    private function processStatements(Account $account, int $userId, iterable $statements): array
    {
        $categoriesByKey = $this->userCategoryService->systemCategoriesByKey($userId);
        $categoryRules = $this->categoryRuleMatcher->activeRulesForUser($userId);

        $otherMonobankAccountIds = Account::query()
            ->where('user_id', $userId)
            ->where('sync_source', 'monobank')
            ->where('currency', $account->currency)
            ->whereKeyNot($account->getKey())
            ->pluck('id')
            ->all();

        $validStatements = collect($statements)
            ->filter(fn (mixed $item): bool => is_array($item) && isset($item['id'], $item['time'], $item['amount']))
            ->values();

        $statementIds = $validStatements
            ->map(fn (array $item): string => (string) $item['id'])
            ->unique()
            ->values()
            ->all();

        /** @var array<string, Transaction> $existingByExternalId */
        $existingByExternalId = [];

        if ($statementIds !== []) {
            Transaction::query()
                ->where('user_id', $userId)
                ->where('external_source', 'monobank')
                ->where(function (Builder $query) use ($statementIds): void {
                    $query->whereIn('external_id', $statementIds)
                        ->orWhereIn('paired_external_id', $statementIds);
                })
                ->get()
                ->each(function (Transaction $transaction) use (&$existingByExternalId): void {
                    if (filled($transaction->external_id)) {
                        $existingByExternalId[(string) $transaction->external_id] = $transaction;
                    }

                    if (filled($transaction->paired_external_id)) {
                        $existingByExternalId[(string) $transaction->paired_external_id] = $transaction;
                    }
                });
        }

        $importedCount = 0;
        $createdTransactions = [];

        foreach ($validStatements as $statementItem) {
            $externalId = (string) $statementItem['id'];
            $amountMinor = (int) $statementItem['amount'];
            $type = $amountMinor >= 0 ? 'income' : 'expense';
            $amount = round(abs($amountMinor) / 100, 2);
            $happenedAt = Carbon::createFromTimestamp((int) $statementItem['time']);

            $existingTransaction = $existingByExternalId[$externalId] ?? null;

            if ($existingTransaction instanceof Transaction) {
                if ($existingTransaction->type === 'transfer') {
                    if ($existingTransaction->external_id === $externalId) {
                        $existingTransaction->fill([
                            'amount' => $amount,
                            'happened_at' => $happenedAt,
                            'external_payload' => $statementItem,
                        ])->save();
                    }

                    continue;
                }

                $bankAttributes = [
                    'account_id' => $account->getKey(),
                    'type' => $type,
                    'amount' => $amount,
                    'happened_at' => $happenedAt,
                    'external_payload' => $statementItem,
                ];

                if ($existingTransaction->category_id === null) {
                    $category = $this->userCategoryService->matchMonobankCategory(
                        $userId,
                        $statementItem,
                        $categoriesByKey,
                        $categoryRules,
                    );
                    $bankAttributes['category_id'] = $category?->getKey();
                }

                $existingTransaction->fill($bankAttributes)->save();

                continue;
            }

            if ($otherMonobankAccountIds !== [] && $amount > 0) {
                $transferCandidate = $this->findMatchingTransferCandidate(
                    $userId,
                    $otherMonobankAccountIds,
                    $type,
                    $amount,
                    $happenedAt,
                );

                if ($transferCandidate instanceof Transaction) {
                    $this->pairInternalTransfer(
                        $transferCandidate,
                        $account,
                        $type,
                        $externalId,
                        $happenedAt,
                        $statementItem,
                    );

                    $existingByExternalId[(string) $transferCandidate->external_id] = $transferCandidate;
                    $existingByExternalId[(string) $transferCandidate->paired_external_id] = $transferCandidate;

                    continue;
                }
            }

            $category = $this->userCategoryService->matchMonobankCategory(
                $userId,
                $statementItem,
                $categoriesByKey,
                $categoryRules,
            );

            $transaction = Transaction::query()->create([
                'user_id' => $userId,
                'account_id' => $account->getKey(),
                'category_id' => $category?->getKey(),
                'created_by' => $userId,
                'type' => $type,
                'external_source' => 'monobank',
                'external_id' => $externalId,
                'amount' => $amount,
                'note' => trim(
                    implode(' | ', array_filter([
                        $statementItem['description'] ?? null,
                        $statementItem['comment'] ?? null,
                        $statementItem['counterName'] ?? null,
                    ])),
                ),
                'happened_at' => $happenedAt,
                'external_payload' => $statementItem,
            ]);

            $existingByExternalId[$externalId] = $transaction;
            $createdTransactions[] = $transaction;
            $importedCount++;
        }

        return [
            'imported_count' => $importedCount,
            'created_transactions' => $createdTransactions,
        ];
    }

    private function tryRegisterWebhook(int $userId, string $token): void
    {
        $user = User::query()->find($userId);

        if (! $user instanceof User) {
            return;
        }

        try {
            $this->registerWebhookForUser($user, $token);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @param  list<int>  $otherMonobankAccountIds
     */
    private function findMatchingTransferCandidate(
        int $userId,
        array $otherMonobankAccountIds,
        string $incomingType,
        float $amount,
        Carbon $happenedAt,
    ): ?Transaction {
        $oppositeType = $incomingType === 'expense' ? 'income' : 'expense';

        return Transaction::query()
            ->where('user_id', $userId)
            ->where('external_source', 'monobank')
            ->whereIn('account_id', $otherMonobankAccountIds)
            ->where('type', $oppositeType)
            ->where('amount', $amount)
            ->whereNull('paired_external_id')
            ->whereBetween('happened_at', [
                $happenedAt->copy()->subSeconds(self::TRANSFER_PAIR_WINDOW_SECONDS),
                $happenedAt->copy()->addSeconds(self::TRANSFER_PAIR_WINDOW_SECONDS),
            ])
            ->get()
            ->sortBy(fn (Transaction $candidate): int => abs($candidate->happened_at->timestamp - $happenedAt->timestamp))
            ->first();
    }

    /**
     * @param  array<string, mixed>  $statementItem
     */
    private function pairInternalTransfer(
        Transaction $candidate,
        Account $currentAccount,
        string $incomingType,
        string $incomingExternalId,
        Carbon $incomingHappenedAt,
        array $statementItem,
    ): void {
        if ($incomingType === 'income') {
            $candidate->forceFill([
                'type' => 'transfer',
                'category_id' => null,
                'transfer_destination_account_id' => $currentAccount->getKey(),
                'paired_external_id' => $incomingExternalId,
            ])->save();

            return;
        }

        $destinationAccountId = $candidate->account_id;
        $incomingLegExternalId = (string) $candidate->external_id;

        $candidate->forceFill([
            'type' => 'transfer',
            'category_id' => null,
            'account_id' => $currentAccount->getKey(),
            'transfer_destination_account_id' => $destinationAccountId,
            'external_id' => $incomingExternalId,
            'paired_external_id' => $incomingLegExternalId,
            'happened_at' => $incomingHappenedAt,
            'external_payload' => $statementItem,
        ])->save();
    }

    private function resolveImportFrom(Account $account): Carbon
    {
        $latestTransactionDate = Transaction::query()
            ->where('user_id', $account->user_id)
            ->where('external_source', 'monobank')
            ->where(function (Builder $query) use ($account): void {
                $query->where('account_id', $account->getKey())
                    ->orWhere('transfer_destination_account_id', $account->getKey());
            })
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

    /**
     * @param  array<string, mixed>  $jar
     */
    private function formatMonobankJarOption(array $jar): string
    {
        $title = trim((string) ($jar['title'] ?? 'Mono jar'));
        $currency = $this->mapCurrencyCodeToIso((int) ($jar['currencyCode'] ?? 980));
        $balance = Number::format(((int) ($jar['balance'] ?? 0)) / 100, 2);
        $goalAmount = ((int) ($jar['goal'] ?? 0)) / 100;

        $details = [
            $title,
            "{$balance} {$currency}",
        ];

        if ($goalAmount > 0) {
            $details[] = __('budget.savings_goals.jar_goal_short', [
                'amount' => Number::format($goalAmount, 2),
                'currency' => $currency,
            ]);
        }

        return implode(' · ', $details);
    }

    /**
     * @param  array<string, mixed>  $jar
     */
    private function applyJarSnapshot(SavingsGoal $goal, array $jar, ?string $token = null): void
    {
        $currency = $this->mapCurrencyCodeToIso((int) ($jar['currencyCode'] ?? 980));
        $currentAmount = round(((int) ($jar['balance'] ?? 0)) / 100, 2);
        $jarGoal = round(((int) ($jar['goal'] ?? 0)) / 100, 2);

        $targetAmount = $jarGoal > 0
            ? $jarGoal
            : ((float) $goal->target_amount > 0 ? (float) $goal->target_amount : max($currentAmount, 1.0));

        $attributes = [
            'currency' => $currency,
            'current_amount' => $currentAmount,
            'target_amount' => $targetAmount,
            'is_completed' => $targetAmount > 0 && $currentAmount >= $targetAmount,
            'last_synced_at' => now(),
        ];

        if (! $goal->exists || blank($goal->name)) {
            $attributes['name'] = trim((string) ($jar['title'] ?? '')) ?: 'Mono jar';
        }

        if ($token !== null) {
            $attributes['sync_token'] = $token;
        }

        $goal->forceFill($attributes)->save();
    }
}
