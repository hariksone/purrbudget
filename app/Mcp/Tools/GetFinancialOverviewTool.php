<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Services\Mcp\McpFinancialOverviewService;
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

#[Name('get_financial_overview')]
#[Title('Get Financial Overview')]
#[Description('Returns a financial overview for the authenticated user: total net worth across accounts, Safe to Spend per day, income/expense/net cashflow for a period, and top expense categories.')]
#[IsReadOnly]
#[IsIdempotent]
class GetFinancialOverviewTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private readonly McpFinancialOverviewService $overviewService,
    ) {}

    public function handle(Request $request): Response|ResponseFactory
    {
        $user = $this->resolveUser($request);

        if ($user === null) {
            return Response::error('Unauthenticated request.');
        }

        $period = is_string($request->get('period')) ? trim((string) $request->get('period')) : 'this_month';
        $dateFrom = is_string($request->get('date_from')) ? trim((string) $request->get('date_from')) : null;
        $dateTo = is_string($request->get('date_to')) ? trim((string) $request->get('date_to')) : null;
        $scope = $this->normalizeScope($request->get('scope'));

        try {
            $payload = $this->overviewService->build(
                user: $user,
                period: $period,
                dateFrom: $dateFrom !== '' ? $dateFrom : null,
                dateTo: $dateTo !== '' ? $dateTo : null,
                scope: $scope,
            );
        } catch (\Throwable) {
            return Response::error('Invalid date range provided. Use YYYY-MM-DD format for date_from and date_to.');
        }

        return Response::structured($payload);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'period' => $schema->string()
                ->enum(['this_month', 'last_month', 'last_7_days', 'last_30_days', 'this_year'])
                ->description('Preset reporting period. Ignored when date_from or date_to is supplied. Defaults to this_month.'),
            'date_from' => $schema->string()
                ->description('Custom period start date in YYYY-MM-DD format (user timezone).'),
            'date_to' => $schema->string()
                ->description('Custom period end date in YYYY-MM-DD format (user timezone).'),
            'scope' => $schema->string()
                ->enum(['all', 'mine', 'family'])
                ->description('Data scope: all accessible accounts/transactions, mine only, or family shared only. Defaults to all.'),
        ];
    }
}
