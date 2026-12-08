<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Budget;
use App\Models\Category;
use App\Services\Family\FamilyAccessService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;

#[Name('upsert_budget')]
#[Title('Create Or Update Budget')]
#[Description('Creates or updates a monthly expense budget for a category (either a recurring monthly default when month is null, or a specific YYYY-MM month).')]
class UpsertBudgetTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private readonly FamilyAccessService $familyAccessService,
    ) {}

    public function handle(Request $request): Response|ResponseFactory
    {
        $user = $this->resolveUser($request);

        if ($user === null) {
            return Response::error('Unauthenticated request.');
        }

        if (($denied = $this->ensureWriteAllowed()) !== null) {
            return $denied;
        }

        $categoryId = is_numeric($request->get('category_id')) ? (int) $request->get('category_id') : 0;
        $amount = is_numeric($request->get('amount')) ? round((float) $request->get('amount'), 2) : 0.0;

        if ($amount <= 0) {
            return Response::error('Budget amount must be greater than 0.');
        }

        $memberUserIds = $this->familyAccessService->familyMemberUserIds($user);
        $foundCategory = Category::query()
            ->whereKey($categoryId)
            ->whereIn('user_id', $memberUserIds)
            ->first();

        if (! $foundCategory instanceof Category) {
            return Response::error('Category not found.');
        }

        if ($foundCategory->type !== 'expense') {
            return Response::error('Budgets can only be created for expense categories.');
        }

        $category = $this->familyAccessService->resolveEquivalentCategoryForOwner(
            (int) $user->getKey(),
            $foundCategory,
        );

        $currency = is_string($request->get('currency')) && trim((string) $request->get('currency')) !== ''
            ? strtoupper(substr(trim((string) $request->get('currency')), 0, 3))
            : $user->preferredBaseCurrency();

        $monthInput = $request->get('month');
        $month = null;

        if (is_string($monthInput) && trim($monthInput) !== '') {
            $trimmedMonth = trim($monthInput);

            if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $trimmedMonth)) {
                return Response::error('Invalid month format. Expected YYYY-MM or null.');
            }

            $month = $trimmedMonth;
        }

        $shareWithFamily = (bool) $request->get('share_with_family', false);
        $familyId = null;

        if ($shareWithFamily) {
            $userFamilyId = $this->familyAccessService->familyIdFor($user);

            if ($userFamilyId === null) {
                return Response::error('You are not a member of a family group.');
            }

            if (! $this->familyAccessService->canEditFamilyResources($user)) {
                return Response::error('Your family role (viewer) does not allow creating or editing shared family budgets.');
            }

            $familyId = $userFamilyId;
        }

        $isActive = (bool) $request->get('is_active', true);

        $existingQuery = Budget::query()
            ->where('currency', $currency)
            ->where('month', $month);

        if ($familyId !== null) {
            $matchingCategoryIds = $this->familyAccessService->matchingCategoryIds($user, (int) $category->getKey());

            $existingQuery
                ->where('family_id', $familyId)
                ->whereIn('category_id', $matchingCategoryIds !== [] ? $matchingCategoryIds : [$category->getKey()]);
        } else {
            $existingQuery
                ->where('user_id', $user->getKey())
                ->whereNull('family_id')
                ->where('category_id', $category->getKey());
        }

        $existing = $existingQuery->first();

        if ($existing instanceof Budget) {
            if (! $this->familyAccessService->canEditBudget($user, $existing)) {
                return Response::error('You do not have permission to update this budget.');
            }

            $existing->forceFill([
                'amount' => $amount,
                'is_active' => $isActive,
            ])->save();

            $budget = $existing->refresh()->load('category');
            $action = 'updated';
        } else {
            $budget = Budget::query()->create([
                'user_id' => $user->getKey(),
                'family_id' => $familyId,
                'category_id' => $category->getKey(),
                'amount' => $amount,
                'currency' => $currency,
                'month' => $month,
                'is_active' => $isActive,
            ]);

            $budget->load('category');
            $action = 'created';
        }

        return Response::structured([
            'action' => $action,
            'budget' => [
                'id' => (int) $budget->getKey(),
                'category_id' => (int) $budget->category_id,
                'category_name' => $budget->category?->display_name,
                'amount' => round((float) $budget->amount, 2),
                'currency' => strtoupper((string) $budget->currency),
                'month' => $budget->month,
                'is_active' => (bool) $budget->is_active,
                'is_family_shared' => $budget->family_id !== null,
            ],
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'category_id' => $schema->integer()
                ->description('Expense category ID for this budget.')
                ->required(),
            'amount' => $schema->number()
                ->min(0.01)
                ->description('Monthly budget limit amount.')
                ->required(),
            'currency' => $schema->string()
                ->description('3-letter currency code (e.g. UAH, USD, EUR). Defaults to user base currency.'),
            'month' => $schema->string()
                ->nullable()
                ->description('Optional specific month in YYYY-MM format, or null for a recurring monthly default.'),
            'share_with_family' => $schema->boolean()
                ->description('Share budget with the family group (requires owner or editor role). Defaults to false.'),
            'is_active' => $schema->boolean()
                ->description('Whether the budget is active. Defaults to true.'),
        ];
    }
}
