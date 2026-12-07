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

    private const CANCELLATION_PAIR_WINDOW_DAYS = 7;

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
     * @param  list<string>  $jarNames
     */
    public function shouldAutoExcludeFromAnalytics(?string $note, array $jarNames = []): bool
    {
        $normalized = mb_strtolower(trim((string) $note), 'UTF-8');

        if ($normalized === '') {
            return false;
        }

        $patterns = [
            'в рамках міграції рахунку',
            'account migration',
            'виплата банки',
            'часткове зняття банки',
            'розбиття банки',
            'поповнення банки',
            'на банку',
            'з банки',
        ];

        foreach ($patterns as $pattern) {
            if (str_contains($normalized, $pattern)) {
                return true;
            }
        }

        foreach ($jarNames as $jarName) {
            $normalizedJar = mb_strtolower(trim($jarName), 'UTF-8');

            if ($normalizedJar === '') {
                continue;
            }

            if (
                str_contains($normalized, "поповнення «{$normalizedJar}»")
                || str_contains($normalized, "зняття «{$normalizedJar}»")
                || str_contains($normalized, "виплата «{$normalizedJar}»")
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Retrospectively repair double-encoded payloads, pair existing Monobank
     * internal/family transfers (including credit-commission transfers),
     * exclude technical migration/jar movements from analytics, and
     * re-categorize generic "Other" / uncategorized Monobank transactions.
     *
     * @return array{paired: int, excluded: int, recategorized: int, repaired_payloads: int}
     */
    public function cleanupExistingTransactions(bool $dryRun = false): array
    {
        $pairedCount = 0;
        $excludedCount = 0;
        $recategorizedCount = 0;
        $repairedPayloadsCount = 0;

        $jarGoals = SavingsGoal::query()
            ->where('external_source', 'monobank_jar')
            ->get(['user_id', 'family_id', 'name']);

        $jarNamesForAccount = static function (?Account $account) use ($jarGoals): array {
            if (! $account instanceof Account) {
                return [];
            }

            return $jarGoals
                ->filter(static function (SavingsGoal $goal) use ($account): bool {
                    if ((int) $goal->user_id === (int) $account->user_id) {
                        return true;
                    }

                    return $account->family_id !== null
                        && (int) $goal->family_id === (int) $account->family_id;
                })
                ->pluck('name')
                ->filter(static fn (mixed $name): bool => filled($name))
                ->map(static fn (mixed $name): string => (string) $name)
                ->unique()
                ->values()
                ->all();
        };

        $transactions = Transaction::query()
            ->where('external_source', 'monobank')
            ->whereIn('type', ['expense', 'income'])
            ->whereNull('paired_external_id')
            ->with(['account:id,user_id,family_id,currency,sync_source', 'category:id,system_key'])
            ->orderBy('happened_at')
            ->orderBy('id')
            ->get();

        foreach ($transactions as $transaction) {
            /** @var Transaction $transaction */
            if (is_string($transaction->external_payload)) {
                $decoded = json_decode($transaction->external_payload, true);

                if (is_array($decoded)) {
                    $repairedPayloadsCount++;

                    if (! $dryRun) {
                        $transaction->forceFill(['external_payload' => $decoded])->save();
                    } else {
                        $transaction->setAttribute('external_payload', $decoded);
                    }
                }
            }
        }

        $expenses = $transactions->where('type', 'expense')->values();
        $incomes = $transactions->where('type', 'income')->values();
        $consumedIds = [];

        foreach ($expenses as $expense) {
            /** @var Transaction $expense */
            if (isset($consumedIds[$expense->getKey()]) || ! $expense->account instanceof Account) {
                continue;
            }

            $expenseJarNames = $jarNamesForAccount($expense->account);

            if ($this->shouldAutoExcludeFromAnalytics($expense->note, $expenseJarNames)) {
                continue;
            }

            $expenseAmount = round((float) $expense->amount, 2);
            $expenseNetAmount = $this->resolveTransferNetAmount(
                $expenseAmount,
                is_array($expense->external_payload) ? $expense->external_payload : null,
            );

            $matchedIncome = $incomes
                ->filter(function (Transaction $income) use ($expense, $expenseAmount, $expenseNetAmount, $consumedIds, $jarNamesForAccount): bool {
                    if (isset($consumedIds[$income->getKey()]) || ! $income->account instanceof Account) {
                        return false;
                    }

                    if ((int) $income->account_id === (int) $expense->account_id) {
                        return false;
                    }

                    if ($this->shouldAutoExcludeFromAnalytics($income->note, $jarNamesForAccount($income->account))) {
                        return false;
                    }

                    $sameUser = (int) $income->account->user_id === (int) $expense->account->user_id;
                    $sameFamily = $expense->account->family_id !== null
                        && (int) $income->account->family_id === (int) $expense->account->family_id;

                    if (! $sameUser && ! $sameFamily) {
                        return false;
                    }

                    if (strtoupper((string) $income->account->currency) !== strtoupper((string) $expense->account->currency)) {
                        return false;
                    }

                    $incomeAmount = round((float) $income->amount, 2);
                    $matchesExact = abs($incomeAmount - $expenseAmount) < 0.005;
                    $matchesNetAfterCommission = $expenseNetAmount < $expenseAmount
                        && abs($incomeAmount - $expenseNetAmount) < 0.005;

                    if (! $matchesExact && ! $matchesNetAfterCommission) {
                        return false;
                    }

                    return abs($income->happened_at->timestamp - $expense->happened_at->timestamp) <= self::TRANSFER_PAIR_WINDOW_SECONDS;
                })
                ->sortBy(fn (Transaction $income): int => abs($income->happened_at->timestamp - $expense->happened_at->timestamp))
                ->first();

            if (! $matchedIncome instanceof Transaction) {
                continue;
            }

            $consumedIds[$expense->getKey()] = true;
            $consumedIds[$matchedIncome->getKey()] = true;

            if (! $dryRun) {
                $incomeAmount = round((float) $matchedIncome->amount, 2);
                $destinationAmount = abs($incomeAmount - $expenseAmount) >= 0.005 ? $incomeAmount : null;

                $expense->forceFill([
                    'type' => 'transfer',
                    'category_id' => null,
                    'exclude_from_analytics' => false,
                    'transfer_destination_account_id' => $matchedIncome->account_id,
                    'destination_amount' => $destinationAmount,
                    'paired_external_id' => $matchedIncome->external_id,
                ])->save();

                $matchedIncome->delete();
            }

            $pairedCount++;
        }

        // Pair cancelled Monobank holds/refunds ("Скасування. Glovo" + matching expense on same card)
        $matchedCancellationIds = [];

        foreach ($incomes as $income) {
            /** @var Transaction $income */
            if (
                isset($consumedIds[$income->getKey()])
                || isset($matchedCancellationIds[$income->getKey()])
                || $income->exclude_from_analytics
                || ! $this->isCancellationNote($income->note)
            ) {
                continue;
            }

            $merchant = $this->extractCancellationMerchant($income->note);
            $incomeAmount = round((float) $income->amount, 2);

            $matchedExpense = $expenses
                ->filter(function (Transaction $expense) use ($income, $incomeAmount, $merchant, $consumedIds, $matchedCancellationIds): bool {
                    if (
                        isset($consumedIds[$expense->getKey()])
                        || isset($matchedCancellationIds[$expense->getKey()])
                        || $expense->exclude_from_analytics
                        || (int) $expense->account_id !== (int) $income->account_id
                    ) {
                        return false;
                    }

                    if (abs(round((float) $expense->amount, 2) - $incomeAmount) >= 0.005) {
                        return false;
                    }

                    $diffSeconds = $income->happened_at->timestamp - $expense->happened_at->timestamp;

                    if ($diffSeconds < -300 || $diffSeconds > (self::CANCELLATION_PAIR_WINDOW_DAYS * 86400)) {
                        return false;
                    }

                    return $this->matchesCancelledExpense($expense, $merchant);
                })
                ->sortBy(function (Transaction $expense) use ($income, $merchant): array {
                    $noteMatches = $merchant !== '' && str_contains(mb_strtolower((string) $expense->note, 'UTF-8'), $merchant);

                    return [
                        $noteMatches ? 0 : 1,
                        abs($income->happened_at->timestamp - $expense->happened_at->timestamp),
                    ];
                })
                ->first();

            if (! $matchedExpense instanceof Transaction) {
                continue;
            }

            $matchedCancellationIds[$income->getKey()] = true;
            $matchedCancellationIds[$matchedExpense->getKey()] = true;

            if (! $dryRun) {
                $matchedExpense->forceFill(['exclude_from_analytics' => true])->save();
                $income->forceFill(['exclude_from_analytics' => true])->save();
            } else {
                $matchedExpense->setAttribute('exclude_from_analytics', true);
                $income->setAttribute('exclude_from_analytics', true);
            }

            $excludedCount += 2;
        }

        $categoriesCacheByUser = [];
        $rulesCacheByUser = [];

        foreach ($transactions as $transaction) {
            /** @var Transaction $transaction */
            if (isset($consumedIds[$transaction->getKey()])) {
                continue;
            }

            $txJarNames = $jarNamesForAccount($transaction->account);

            if (! $transaction->exclude_from_analytics && $this->shouldAutoExcludeFromAnalytics($transaction->note, $txJarNames)) {
                if (! $dryRun) {
                    $transaction->forceFill(['exclude_from_analytics' => true])->save();
                }

                $excludedCount++;
            }

            $currentSystemKey = $transaction->category?->system_key;
            $isGenericOrUncategorized = $transaction->category_id === null
                || in_array($currentSystemKey, ['expense_other', 'income_other'], true);

            if (! $isGenericOrUncategorized) {
                continue;
            }

            $ownerId = (int) $transaction->user_id;

            if (! isset($categoriesCacheByUser[$ownerId])) {
                $categoriesCacheByUser[$ownerId] = $this->userCategoryService->systemCategoriesByKey($ownerId);
                $rulesCacheByUser[$ownerId] = $this->categoryRuleMatcher->activeRulesForUser($ownerId);
            }

            $payload = is_array($transaction->external_payload) ? $transaction->external_payload : [];
            $amountMinor = (int) round((float) $transaction->amount * 100);
            $statementItem = [
                'amount' => $transaction->type === 'income' ? $amountMinor : -$amountMinor,
                'description' => $payload['description'] ?? $transaction->note,
                'comment' => $payload['comment'] ?? null,
                'counterName' => $payload['counterName'] ?? null,
                'mcc' => $payload['mcc'] ?? null,
            ];

            $matchedCategory = $this->userCategoryService->matchMonobankCategory(
                $ownerId,
                $statementItem,
                $categoriesCacheByUser[$ownerId],
                $rulesCacheByUser[$ownerId],
            );

            if (
                $matchedCategory === null
                || (int) $matchedCategory->getKey() === (int) $transaction->category_id
                || in_array($matchedCategory->system_key, ['expense_other', 'income_other'], true)
            ) {
                continue;
            }

            if (! $dryRun) {
                $transaction->forceFill(['category_id' => $matchedCategory->getKey()])->save();
            }

            $recategorizedCount++;
        }

        return [
            'paired' => $pairedCount,
            'excluded' => $excludedCount,
            'recategorized' => $recategorizedCount,
            'repaired_payloads' => $repairedPayloadsCount,
        ];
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

        $importedCount = $this->syncAccount($account, null, $userId, $monobankAccount, notifyCreated: false);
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

                try {
                    $this->notificationDispatchService->notifyMonobankTransaction($createdTransaction);
                } catch (Throwable $exception) {
                    report($exception);
                }

                try {
                    $this->notificationDispatchService->notifyBudgetAlertForTransaction($createdTransaction);
                } catch (Throwable $exception) {
                    report($exception);
                }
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

    public function syncAccount(
        Account $account,
        ?Carbon $importFrom = null,
        ?int $userId = null,
        ?array $monobankAccount = null,
        bool $notifyCreated = true,
    ): int {
        if ($account->sync_source !== 'monobank' || blank($account->sync_token) || blank($account->external_account_id)) {
            throw new RuntimeException('Account is not configured for Monobank sync.');
        }

        $userId ??= $account->user_id;

        if (blank($userId)) {
            throw new RuntimeException('Account owner is required for Monobank sync.');
        }

        $wasPreviouslySynced = $account->last_synced_at !== null;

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

            if ($notifyCreated && $wasPreviouslySynced) {
                $freshCutoff = now()->subDay();

                foreach ($result['created_transactions'] as $createdTransaction) {
                    if ($createdTransaction->happened_at === null || $createdTransaction->happened_at->lt($freshCutoff)) {
                        continue;
                    }

                    $createdTransaction->setRelation('account', $account);

                    try {
                        $this->notificationDispatchService->notifyMonobankTransaction($createdTransaction);
                    } catch (Throwable $exception) {
                        report($exception);
                    }

                    try {
                        $this->notificationDispatchService->notifyBudgetAlertForTransaction($createdTransaction);
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }
            }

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

        $peerAccounts = Account::query()
            ->where('sync_source', 'monobank')
            ->where('currency', $account->currency)
            ->whereKeyNot($account->getKey())
            ->where(function (Builder $query) use ($account, $userId): void {
                $query->where('user_id', $userId);

                if ($account->family_id !== null) {
                    $query->orWhere('family_id', $account->family_id);
                }
            })
            ->get(['id', 'user_id']);

        $otherMonobankAccountIds = $peerAccounts
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $peerUserIds = array_values(array_unique([
            $userId,
            ...$peerAccounts->pluck('user_id')->map(static fn (mixed $id): int => (int) $id)->all(),
        ]));

        $connectedJarNames = SavingsGoal::query()
            ->where('external_source', 'monobank_jar')
            ->where(function (Builder $query) use ($account, $peerUserIds): void {
                $query->whereIn('user_id', $peerUserIds);

                if ($account->family_id !== null) {
                    $query->orWhere('family_id', $account->family_id);
                }
            })
            ->pluck('name')
            ->filter(static fn (mixed $name): bool => filled($name))
            ->map(static fn (mixed $name): string => (string) $name)
            ->unique()
            ->values()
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
                ->whereIn('user_id', $peerUserIds)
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

            $note = trim(
                implode(' | ', array_filter([
                    $statementItem['description'] ?? null,
                    $statementItem['comment'] ?? null,
                    $statementItem['counterName'] ?? null,
                ])),
            );
            $excludeFromAnalytics = $this->shouldAutoExcludeFromAnalytics($note, $connectedJarNames);

            if ($type === 'income' && ! $excludeFromAnalytics && $this->isCancellationNote($note)) {
                $cancelledExpense = $this->findMatchingCancelledExpense($account, $amount, $happenedAt, $note);

                if ($cancelledExpense instanceof Transaction) {
                    $cancelledExpense->forceFill(['exclude_from_analytics' => true])->save();
                    $excludeFromAnalytics = true;
                }
            }

            if ($otherMonobankAccountIds !== [] && $amount > 0 && ! $excludeFromAnalytics) {
                $transferCandidate = $this->findMatchingTransferCandidate(
                    $peerUserIds,
                    $otherMonobankAccountIds,
                    $type,
                    $amount,
                    $happenedAt,
                    $statementItem,
                );

                if ($transferCandidate instanceof Transaction) {
                    $this->pairInternalTransfer(
                        $transferCandidate,
                        $account,
                        $type,
                        $externalId,
                        $happenedAt,
                        $statementItem,
                        $amount,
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
                'note' => $note,
                'exclude_from_analytics' => $excludeFromAnalytics,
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
     * @param  list<int>  $peerUserIds
     * @param  list<int>  $otherMonobankAccountIds
     * @param  array<string, mixed>  $statementItem
     */
    private function findMatchingTransferCandidate(
        array $peerUserIds,
        array $otherMonobankAccountIds,
        string $incomingType,
        float $amount,
        Carbon $happenedAt,
        array $statementItem = [],
    ): ?Transaction {
        $oppositeType = $incomingType === 'expense' ? 'income' : 'expense';
        $incomingNetAmount = $incomingType === 'expense'
            ? $this->resolveTransferNetAmount($amount, $statementItem)
            : $amount;

        return Transaction::query()
            ->whereIn('user_id', $peerUserIds)
            ->where('external_source', 'monobank')
            ->whereIn('account_id', $otherMonobankAccountIds)
            ->where('type', $oppositeType)
            ->where('exclude_from_analytics', false)
            ->whereNull('paired_external_id')
            ->whereBetween('happened_at', [
                $happenedAt->copy()->subSeconds(self::TRANSFER_PAIR_WINDOW_SECONDS),
                $happenedAt->copy()->addSeconds(self::TRANSFER_PAIR_WINDOW_SECONDS),
            ])
            ->get()
            ->filter(function (Transaction $candidate) use ($incomingType, $amount, $incomingNetAmount): bool {
                $candidateAmount = round((float) $candidate->amount, 2);

                if (abs($candidateAmount - $amount) < 0.005) {
                    return true;
                }

                if ($incomingType === 'expense' && $incomingNetAmount < $amount) {
                    return abs($candidateAmount - $incomingNetAmount) < 0.005;
                }

                if ($incomingType === 'income') {
                    $candidatePayload = is_array($candidate->external_payload) ? $candidate->external_payload : null;
                    $candidateNet = $this->resolveTransferNetAmount($candidateAmount, $candidatePayload);

                    return $candidateNet < $candidateAmount && abs($candidateNet - $amount) < 0.005;
                }

                return false;
            })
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
        float $incomingAmount,
    ): void {
        if ($incomingType === 'income') {
            $outgoingAmount = round((float) $candidate->amount, 2);
            $destinationAmount = abs($incomingAmount - $outgoingAmount) >= 0.005 ? $incomingAmount : null;

            $candidate->forceFill([
                'type' => 'transfer',
                'category_id' => null,
                'exclude_from_analytics' => false,
                'transfer_destination_account_id' => $currentAccount->getKey(),
                'destination_amount' => $destinationAmount,
                'paired_external_id' => $incomingExternalId,
            ])->save();

            return;
        }

        $destinationAccountId = $candidate->account_id;
        $incomingLegExternalId = (string) $candidate->external_id;
        $receivedAmount = round((float) $candidate->amount, 2);
        $destinationAmount = abs($receivedAmount - $incomingAmount) >= 0.005 ? $receivedAmount : null;

        $candidate->forceFill([
            'type' => 'transfer',
            'category_id' => null,
            'exclude_from_analytics' => false,
            'user_id' => $currentAccount->user_id,
            'created_by' => $currentAccount->user_id,
            'account_id' => $currentAccount->getKey(),
            'transfer_destination_account_id' => $destinationAccountId,
            'amount' => $incomingAmount,
            'destination_amount' => $destinationAmount,
            'external_id' => $incomingExternalId,
            'paired_external_id' => $incomingLegExternalId,
            'happened_at' => $incomingHappenedAt,
            'external_payload' => $statementItem,
        ])->save();
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function resolveTransferNetAmount(float $amount, ?array $payload): float
    {
        if (! is_array($payload) || ! isset($payload['commissionRate']) || ! is_numeric($payload['commissionRate'])) {
            return round($amount, 2);
        }

        $commission = round(abs((int) $payload['commissionRate']) / 100, 2);

        if ($commission <= 0) {
            return round($amount, 2);
        }

        return max(0.0, round($amount - $commission, 2));
    }

    public function isCancellationNote(?string $note): bool
    {
        $normalized = mb_strtolower(trim((string) $note), 'UTF-8');

        if ($normalized === '') {
            return false;
        }

        foreach (['скасуван', 'reversal', 'refund', 'cancel'] as $keyword) {
            if (str_contains($normalized, $keyword)) {
                return true;
            }
        }

        return false;
    }

    private function extractCancellationMerchant(?string $note): string
    {
        $normalized = mb_strtolower(trim((string) $note), 'UTF-8');
        $stripped = preg_replace(
            '/^(?:скасування|повернення|reversal|refund|cancellation|cancel)[\s.:–—-]+/iu',
            '',
            $normalized,
        );
        $clean = trim((string) $stripped);
        $primaryPart = explode('|', $clean)[0];

        return trim($primaryPart);
    }

    private function matchesCancelledExpense(Transaction $expense, string $merchant): bool
    {
        $expenseNote = mb_strtolower(trim((string) $expense->note), 'UTF-8');

        if ($merchant !== '' && $expenseNote !== '' && str_contains($expenseNote, $merchant)) {
            return true;
        }

        $payload = is_array($expense->external_payload) ? $expense->external_payload : [];

        return ! empty($payload['hold']);
    }

    private function findMatchingCancelledExpense(
        Account $account,
        float $amount,
        Carbon $happenedAt,
        string $cancellationNote,
    ): ?Transaction {
        $merchant = $this->extractCancellationMerchant($cancellationNote);

        return Transaction::query()
            ->where('account_id', $account->getKey())
            ->where('external_source', 'monobank')
            ->where('type', 'expense')
            ->where('amount', $amount)
            ->where('exclude_from_analytics', false)
            ->whereNull('paired_external_id')
            ->whereBetween('happened_at', [
                $happenedAt->copy()->subDays(self::CANCELLATION_PAIR_WINDOW_DAYS),
                $happenedAt->copy()->addMinutes(5),
            ])
            ->get()
            ->filter(fn (Transaction $candidate): bool => $this->matchesCancelledExpense($candidate, $merchant))
            ->sortBy(function (Transaction $candidate) use ($happenedAt, $merchant): array {
                $noteMatches = $merchant !== '' && str_contains(mb_strtolower((string) $candidate->note, 'UTF-8'), $merchant);

                return [
                    $noteMatches ? 0 : 1,
                    abs($happenedAt->timestamp - $candidate->happened_at->timestamp),
                ];
            })
            ->first();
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
