<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Services\Budgets\BudgetProgressService;
use App\Services\Family\FamilyAccessService;
use Carbon\Carbon;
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

#[Name('get_budgets_progress')]
#[Title('Get Budgets Progress')]
#[Description('Returns active monthly budget limits, actual spent amounts, remaining amounts, percentages, and statuses (ok, warning, exceeded) for a given month.')]
#[IsReadOnly]
#[IsIdempotent]
class GetBudgetsProgressTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private readonly BudgetProgressService $budgetProgressService,
        private readonly FamilyAccessService $familyAccessService,
    ) {}

    public function handle(Request $request): Response|ResponseFactory
    {
        $user = $this->resolveUser($request);

        if ($user === null) {
            return Response::error('Unauthenticated request.');
        }

        $timezone = $user->preferredTimezone();
        $scope = $this->normalizeScope($request->get('scope'));
        $monthInput = is_string($request->get('month')) ? trim((string) $request->get('month')) : '';
        $categoryId = is_numeric($request->get('category_id')) ? (int) $request->get('category_id') : null;

        if ($monthInput !== '') {
            if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $monthInput)) {
                return Response::error('Invalid month format. Expected YYYY-MM (for example, 2026-12).');
            }

            $monthAnchor = Carbon::createFromFormat('Y-m', $monthInput, $timezone)->startOfMonth();
        } else {
            $monthAnchor = now($timezone)->startOfMonth();
        }

        $periodStartUtc = $monthAnchor->copy()->startOfMonth()->utc();
        $periodEndUtc = $monthAnchor->copy()->endOfMonth()->utc();

        $progress = $this->budgetProgressService->progressForUser(
            user: $user,
            periodStart: $periodStartUtc,
            periodEnd: $periodEndUtc,
            categoryId: $categoryId,
            scope: $scope,
        );

        $items = $progress->map(function (array $entry) use ($user): array {
            $budget = $entry['budget'];

            return [
                'id' => (int) $budget->getKey(),
                'category_id' => $budget->category_id !== null ? (int) $budget->category_id : null,
                'category_name' => $budget->category?->display_name,
                'currency' => strtoupper((string) $budget->currency) ?: 'UAH',
                'limit' => $entry['limit'],
                'spent' => $entry['spent'],
                'remaining' => $entry['remaining'],
                'percentage' => $entry['percentage'],
                'status' => $entry['status'],
                'month' => $budget->month,
                'is_recurring_default' => $budget->month === null,
                'is_family_shared' => $budget->family_id !== null,
                'can_edit' => $this->familyAccessService->canEditBudget($user, $budget),
            ];
        })->values()->all();

        return Response::structured([
            'month' => $monthAnchor->format('Y-m'),
            'scope' => $scope,
            'count' => count($items),
            'budgets' => $items,
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'month' => $schema->string()
                ->description('Target month in YYYY-MM format (user timezone). Defaults to the current month.'),
            'scope' => $schema->string()
                ->enum(['all', 'mine', 'family'])
                ->description('Filter budgets by ownership: all, mine, or family. Defaults to all.'),
            'category_id' => $schema->integer()
                ->description('Optional category ID to inspect a specific budget.'),
        ];
    }
}
