<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Services\Categories\CategoryRuleMatcher;
use App\Services\Family\FamilyAccessService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;

#[Name('create_category_rule')]
#[Title('Create Category Rule')]
#[Description('Creates an automatic categorization rule by merchant/note text (comma-separated phrases) and/or MCC code, optionally applying it retroactively to existing transactions.')]
class CreateCategoryRuleTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private readonly FamilyAccessService $familyAccessService,
        private readonly CategoryRuleMatcher $categoryRuleMatcher,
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
        $memberUserIds = $this->familyAccessService->familyMemberUserIds($user);

        $foundCategory = Category::query()
            ->whereKey($categoryId)
            ->whereIn('user_id', $memberUserIds)
            ->first();

        if (! $foundCategory instanceof Category) {
            return Response::error('Category not found.');
        }

        $category = $this->familyAccessService->resolveEquivalentCategoryForOwner(
            (int) $user->getKey(),
            $foundCategory,
        );

        $matchText = is_string($request->get('match_text'))
            ? Str::limit(trim((string) $request->get('match_text')), 255, '')
            : null;

        if ($matchText === '') {
            $matchText = null;
        }

        $mcc = is_numeric($request->get('mcc')) ? (int) $request->get('mcc') : null;

        if ($mcc !== null && ($mcc < 1 || $mcc > 9999)) {
            return Response::error('MCC must be an integer between 1 and 9999.');
        }

        if ($matchText === null && $mcc === null) {
            return Response::error('At least one matching criterion (match_text or mcc) is required.');
        }

        $transactionTypeInput = is_string($request->get('transaction_type'))
            ? strtolower(trim((string) $request->get('transaction_type')))
            : null;

        $transactionType = match ($transactionTypeInput) {
            'expense', 'income' => $transactionTypeInput,
            'any', '' => null,
            default => $category->type,
        };

        $priority = is_numeric($request->get('priority'))
            ? max(0, min(1000, (int) $request->get('priority')))
            : 100;

        $rule = CategoryRule::query()->create([
            'user_id' => $user->getKey(),
            'category_id' => $category->getKey(),
            'transaction_type' => $transactionType,
            'match_text' => $matchText,
            'mcc' => $mcc,
            'priority' => $priority,
            'is_active' => true,
        ]);

        $applyExisting = (bool) $request->get('apply_existing', false);
        $onlyUncategorized = (bool) $request->get('only_uncategorized', false);
        $updatedTransactionsCount = 0;

        if ($applyExisting) {
            $updatedTransactionsCount = $this->categoryRuleMatcher->applyRulesToExistingTransactions(
                user: $user,
                singleRule: $rule,
                onlyUncategorized: $onlyUncategorized,
            );
        }

        return Response::structured([
            'created' => true,
            'rule' => [
                'id' => (int) $rule->getKey(),
                'category_id' => (int) $category->getKey(),
                'category_name' => $category->display_name,
                'transaction_type' => $rule->transaction_type,
                'match_text' => $rule->match_text,
                'mcc' => $rule->mcc,
                'priority' => (int) $rule->priority,
                'is_active' => (bool) $rule->is_active,
            ],
            'applied_to_existing' => $applyExisting,
            'updated_transactions_count' => $updatedTransactionsCount,
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'category_id' => $schema->integer()
                ->description('Target category ID to assign when the rule matches.')
                ->required(),
            'match_text' => $schema->string()
                ->max(255)
                ->description('Case-insensitive substring or comma-separated phrases to match against note/merchant description.'),
            'mcc' => $schema->integer()
                ->min(1)
                ->max(9999)
                ->description('Optional 4-digit Merchant Category Code (MCC).'),
            'transaction_type' => $schema->string()
                ->enum(['expense', 'income', 'any'])
                ->description('Limit matching to expense, income, or any. Defaults to the selected category type.'),
            'priority' => $schema->integer()
                ->min(0)
                ->max(1000)
                ->description('Rule priority (higher runs first). Defaults to 100.'),
            'apply_existing' => $schema->boolean()
                ->description('When true, immediately applies this rule to existing accessible transactions. Defaults to false.'),
            'only_uncategorized' => $schema->boolean()
                ->description('Used with apply_existing: only update transactions that currently have no category. Defaults to false.'),
        ];
    }
}
