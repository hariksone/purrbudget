<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Transaction;
use App\Services\Family\FamilyAccessService;
use App\Services\Transactions\TransactionFilterService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_transactions')]
#[Title('List Transactions')]
#[Description('Lists transactions with rich filtering (period or custom date range, search text, type, account, category, uncategorized, analytics inclusion, personal/family scope) plus summary totals.')]
#[IsReadOnly]
#[IsIdempotent]
class ListTransactionsTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private readonly FamilyAccessService $familyAccessService,
        private readonly TransactionFilterService $transactionFilterService,
    ) {}

    public function handle(Request $request): Response|ResponseFactory
    {
        $user = $this->resolveUser($request);

        if ($user === null) {
            return Response::error('Unauthenticated request.');
        }

        $timezone = $user->preferredTimezone();
        $scope = $this->normalizeScope($request->get('scope'));
        $period = is_string($request->get('period')) ? trim((string) $request->get('period')) : null;
        $dateFrom = is_string($request->get('date_from')) ? trim((string) $request->get('date_from')) : null;
        $dateTo = is_string($request->get('date_to')) ? trim((string) $request->get('date_to')) : null;

        if ($dateFrom === '' || $dateFrom === null) {
            $dateFrom = null;
        }

        if ($dateTo === '' || $dateTo === null) {
            $dateTo = null;
        }

        if ($dateFrom === null && $dateTo === null) {
            [$dateFrom, $dateTo] = $this->resolvePeriodDates($timezone, $period ?? 'this_month');
        }

        $analytics = is_string($request->get('analytics')) ? strtolower(trim((string) $request->get('analytics'))) : null;
        $limit = max(1, min(100, (int) $request->get('limit', 30)));

        $filters = [
            'scope' => $scope,
            'search' => is_string($request->get('search')) ? trim((string) $request->get('search')) : null,
            'type' => is_string($request->get('type')) ? strtolower(trim((string) $request->get('type'))) : null,
            'account_id' => is_numeric($request->get('account_id')) ? (int) $request->get('account_id') : null,
            'category_id' => is_numeric($request->get('category_id')) ? (int) $request->get('category_id') : null,
            'uncategorized' => (bool) $request->get('uncategorized', false),
            'analytics' => in_array($analytics, ['included', 'excluded'], true) ? $analytics : null,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
        ];

        $baseQuery = $this->familyAccessService->accessibleTransactionsQuery($user, $scope);
        $this->transactionFilterService->apply($baseQuery, $user, $filters);

        $totalMatched = (clone $baseQuery)->count();

        $summaryRows = (clone $baseQuery)
            ->leftJoin('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->where('transactions.exclude_from_analytics', false)
            ->whereIn('transactions.type', ['income', 'expense'])
            ->selectRaw("transactions.type, COALESCE(accounts.currency, 'UAH') as currency, SUM(transactions.amount) as total_amount")
            ->groupBy('transactions.type', 'accounts.currency')
            ->get();

        $incomeByCurrency = [];
        $expenseByCurrency = [];

        foreach ($summaryRows as $row) {
            $currency = strtoupper((string) $row->currency) ?: 'UAH';
            $amount = round((float) $row->total_amount, 2);

            if ($row->type === 'income') {
                $incomeByCurrency[$currency] = round(($incomeByCurrency[$currency] ?? 0.0) + $amount, 2);
            } elseif ($row->type === 'expense') {
                $expenseByCurrency[$currency] = round(($expenseByCurrency[$currency] ?? 0.0) + $amount, 2);
            }
        }

        $transactions = (clone $baseQuery)
            ->with([
                'account:id,name,currency,family_id,sync_source',
                'transferDestinationAccount:id,name,currency,family_id',
                'category:id,name,system_key,type',
            ])
            ->orderByDesc('transactions.happened_at')
            ->orderByDesc('transactions.id')
            ->limit($limit)
            ->get()
            ->map(function (Transaction $transaction) use ($user, $timezone): array {
                $payload = is_array($transaction->external_payload) ? $transaction->external_payload : [];
                $mcc = isset($payload['mcc']) && is_numeric($payload['mcc']) ? (int) $payload['mcc'] : null;

                return [
                    'id' => (int) $transaction->getKey(),
                    'type' => (string) $transaction->type,
                    'amount' => round((float) $transaction->amount, 2),
                    'currency' => strtoupper((string) ($transaction->account?->currency ?: 'UAH')),
                    'destination_amount' => $transaction->destination_amount !== null ? round((float) $transaction->destination_amount, 2) : null,
                    'destination_currency' => $transaction->transferDestinationAccount !== null
                        ? strtoupper((string) ($transaction->transferDestinationAccount->currency ?: 'UAH'))
                        : null,
                    'happened_at' => $transaction->happened_at?->copy()->timezone($timezone)->toIso8601String(),
                    'note' => $transaction->note,
                    'exclude_from_analytics' => (bool) $transaction->exclude_from_analytics,
                    'external_source' => $transaction->external_source,
                    'is_monobank' => $transaction->external_source === 'monobank',
                    'mcc' => $mcc,
                    'account' => $transaction->account !== null ? [
                        'id' => (int) $transaction->account->getKey(),
                        'name' => (string) $transaction->account->name,
                        'currency' => strtoupper((string) $transaction->account->currency),
                    ] : null,
                    'destination_account' => $transaction->transferDestinationAccount !== null ? [
                        'id' => (int) $transaction->transferDestinationAccount->getKey(),
                        'name' => (string) $transaction->transferDestinationAccount->name,
                        'currency' => strtoupper((string) $transaction->transferDestinationAccount->currency),
                    ] : null,
                    'category' => $transaction->category !== null ? [
                        'id' => (int) $transaction->category->getKey(),
                        'name' => $transaction->category->display_name,
                        'system_key' => $transaction->category->system_key,
                    ] : null,
                    'can_edit' => $this->familyAccessService->canEditTransaction($user, $transaction),
                ];
            })
            ->values()
            ->all();

        return Response::structured([
            'filters' => [
                'scope' => $scope,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'type' => $filters['type'],
                'search' => $filters['search'],
                'account_id' => $filters['account_id'],
                'category_id' => $filters['category_id'],
                'uncategorized' => $filters['uncategorized'],
                'analytics' => $filters['analytics'] ?? 'all',
            ],
            'total_matched' => $totalMatched,
            'returned' => count($transactions),
            'summary' => [
                'income_by_currency' => $incomeByCurrency,
                'expense_by_currency' => $expenseByCurrency,
            ],
            'transactions' => $transactions,
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'period' => $schema->string()
                ->enum(['this_month', 'last_month', 'last_7_days', 'last_30_days', 'this_year', 'all'])
                ->description('Date range preset. Defaults to this_month when date_from/date_to are omitted. Use "all" for no date limit.'),
            'date_from' => $schema->string()
                ->description('Start date (YYYY-MM-DD in user timezone).'),
            'date_to' => $schema->string()
                ->description('End date (YYYY-MM-DD in user timezone).'),
            'search' => $schema->string()
                ->description('Search text matching transaction note, merchant, account, or category name.'),
            'type' => $schema->string()
                ->enum(['expense', 'income', 'transfer'])
                ->description('Filter by transaction type.'),
            'account_id' => $schema->integer()
                ->description('Filter transactions involving a specific account ID.'),
            'category_id' => $schema->integer()
                ->description('Filter transactions by category ID (includes family-equivalent categories and subcategories).'),
            'uncategorized' => $schema->boolean()
                ->description('When true, returns only non-transfer transactions without a category.'),
            'analytics' => $schema->string()
                ->enum(['all', 'included', 'excluded'])
                ->description('Filter by analytics inclusion flag. Defaults to all.'),
            'scope' => $schema->string()
                ->enum(['all', 'mine', 'family'])
                ->description('Ownership scope: all, mine, or family. Defaults to all.'),
            'limit' => $schema->integer()
                ->min(1)
                ->max(100)
                ->description('Maximum number of transactions to return (1-100, default 30).'),
        ];
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function resolvePeriodDates(string $timezone, string $period): array
    {
        $now = now($timezone);

        return match ($period) {
            'all' => [null, null],
            'last_month' => [
                $now->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(),
                $now->copy()->subMonthNoOverflow()->endOfMonth()->toDateString(),
            ],
            'last_7_days' => [
                $now->copy()->subDays(6)->toDateString(),
                $now->toDateString(),
            ],
            'last_30_days' => [
                $now->copy()->subDays(29)->toDateString(),
                $now->toDateString(),
            ],
            'this_year' => [
                $now->copy()->startOfYear()->toDateString(),
                $now->toDateString(),
            ],
            default => [
                $now->copy()->startOfMonth()->toDateString(),
                $now->copy()->endOfMonth()->toDateString(),
            ],
        };
    }
}
