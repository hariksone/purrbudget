<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Account;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Family\FamilyAccessService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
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

#[Name('list_accounts')]
#[Title('List Accounts')]
#[Description('Lists accessible personal and shared family accounts with balances, currencies, credit limits, sync status, and permission flags.')]
#[IsReadOnly]
#[IsIdempotent]
class ListAccountsTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private readonly FamilyAccessService $familyAccessService,
        private readonly CurrencyExchangeService $currencyExchangeService,
    ) {}

    public function handle(Request $request): Response|ResponseFactory
    {
        $user = $this->resolveUser($request);

        if ($user === null) {
            return Response::error('Unauthenticated request.');
        }

        $scope = $this->normalizeScope($request->get('scope'));
        $includeArchived = (bool) $request->get('include_archived', false);
        $timezone = $user->preferredTimezone();
        $baseCurrency = $user->preferredBaseCurrency();

        $accounts = $this->familyAccessService
            ->accessibleAccountsQuery($user, $scope)
            ->when(
                ! $includeArchived,
                fn (Builder $query): Builder => $query->where('accounts.is_archived', false),
            )
            ->with('user:id,name')
            ->orderBy('accounts.is_archived')
            ->orderBy('accounts.name')
            ->get();

        $totalsByCurrency = [];

        $items = $accounts->map(function (Account $account) use ($user, $timezone, &$totalsByCurrency): array {
            $currency = strtoupper((string) $account->currency) ?: 'UAH';
            $balance = round((float) $account->balance, 2);

            if (! $account->is_archived) {
                $totalsByCurrency[$currency] = round(($totalsByCurrency[$currency] ?? 0.0) + $balance, 2);
            }

            return [
                'id' => (int) $account->getKey(),
                'name' => (string) $account->name,
                'type' => (string) $account->type,
                'currency' => $currency,
                'balance' => $balance,
                'credit_limit' => $account->credit_limit !== null ? round((float) $account->credit_limit, 2) : null,
                'is_archived' => (bool) $account->is_archived,
                'sync_source' => $account->sync_source,
                'is_monobank' => $account->sync_source === 'monobank',
                'last_synced_at' => $account->last_synced_at?->copy()->timezone($timezone)->toIso8601String(),
                'is_family_shared' => $account->family_id !== null,
                'is_mine' => (int) $account->user_id === (int) $user->getKey(),
                'owner_name' => $account->user?->name,
                'can_transact' => $this->familyAccessService->canTransactOnAccount($user, $account),
            ];
        })->values()->all();

        $netWorthBase = $this->currencyExchangeService->convertTotalsToBaseCurrency(
            $totalsByCurrency,
            $baseCurrency,
        );

        return Response::structured([
            'scope' => $scope,
            'base_currency' => $baseCurrency,
            'count' => count($items),
            'net_worth_base' => $netWorthBase,
            'totals_by_currency' => $totalsByCurrency,
            'accounts' => $items,
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'scope' => $schema->string()
                ->enum(['all', 'mine', 'family'])
                ->description('Filter accounts by ownership: all, mine, or family. Defaults to all.'),
            'include_archived' => $schema->boolean()
                ->description('Whether to include archived accounts. Defaults to false.'),
        ];
    }
}
