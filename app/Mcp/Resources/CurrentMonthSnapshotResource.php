<?php

namespace App\Mcp\Resources;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Account;
use App\Services\Budgets\BudgetProgressService;
use App\Services\Family\FamilyAccessService;
use App\Services\Mcp\McpFinancialOverviewService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('current_month_snapshot')]
#[Title('Current Month Financial Snapshot')]
#[Description('Compact JSON snapshot of the current month: overview KPIs, Safe to Spend, active accounts, and monthly budget progress.')]
#[Uri('purrbudget://snapshot/current-month')]
#[MimeType('application/json')]
class CurrentMonthSnapshotResource extends Resource
{
    use AuthorizesMcpRequests;

    public function __construct(
        private readonly McpFinancialOverviewService $overviewService,
        private readonly BudgetProgressService $budgetProgressService,
        private readonly FamilyAccessService $familyAccessService,
    ) {}

    public function handle(Request $request): Response
    {
        $user = $this->resolveUser($request);

        if ($user === null) {
            return Response::error('Unauthenticated request.');
        }

        $overview = $this->overviewService->build($user, period: 'this_month', scope: 'all');

        $accounts = $this->familyAccessService
            ->accessibleAccountsQuery($user, 'all')
            ->where('accounts.is_archived', false)
            ->orderBy('accounts.name')
            ->get()
            ->map(static fn (Account $account): array => [
                'id' => (int) $account->getKey(),
                'name' => (string) $account->name,
                'type' => (string) $account->type,
                'currency' => strtoupper((string) $account->currency) ?: 'UAH',
                'balance' => round((float) $account->balance, 2),
                'is_family_shared' => $account->family_id !== null,
            ])
            ->values()
            ->all();

        $budgets = $this->budgetProgressService
            ->progressForUser($user)
            ->map(static fn (array $entry): array => [
                'id' => (int) $entry['budget']->getKey(),
                'category_name' => $entry['budget']->category?->display_name,
                'currency' => strtoupper((string) $entry['budget']->currency) ?: 'UAH',
                'spent' => $entry['spent'],
                'limit' => $entry['limit'],
                'remaining' => $entry['remaining'],
                'percentage' => $entry['percentage'],
                'status' => $entry['status'],
            ])
            ->values()
            ->all();

        $payload = [
            'generated_at' => now($user->preferredTimezone())->toIso8601String(),
            'overview' => $overview,
            'accounts' => $accounts,
            'budgets' => $budgets,
        ];

        return Response::text((string) json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT,
        ));
    }
}
