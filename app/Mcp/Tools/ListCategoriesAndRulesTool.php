<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Services\Categories\UserCategoryService;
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

#[Name('list_categories_and_rules')]
#[Title('List Categories And Rules')]
#[Description('Lists available income/expense categories and auto-categorization rules (by merchant text and/or MCC code).')]
#[IsReadOnly]
#[IsIdempotent]
class ListCategoriesAndRulesTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private readonly UserCategoryService $userCategoryService,
        private readonly FamilyAccessService $familyAccessService,
    ) {}

    public function handle(Request $request): Response|ResponseFactory
    {
        $user = $this->resolveUser($request);

        if ($user === null) {
            return Response::error('Unauthenticated request.');
        }

        $this->userCategoryService->ensureDefaultCategories($user);

        $type = is_string($request->get('type')) ? strtolower(trim((string) $request->get('type'))) : null;

        if (! in_array($type, ['expense', 'income'], true)) {
            $type = null;
        }

        $includeInactiveRules = (bool) $request->get('include_inactive_rules', false);

        $categories = Category::query()
            ->where('user_id', $user->getKey())
            ->when(
                $type !== null,
                fn (Builder $query): Builder => $query->where('type', $type),
            )
            ->orderBy('type')
            ->orderBy('name')
            ->get()
            ->map(static fn (Category $category): array => [
                'id' => (int) $category->getKey(),
                'name' => (string) $category->name,
                'display_name' => $category->display_name,
                'type' => (string) $category->type,
                'system_key' => $category->system_key,
                'parent_id' => $category->parent_id !== null ? (int) $category->parent_id : null,
            ])
            ->values()
            ->all();

        $memberUserIds = $this->familyAccessService->familyMemberUserIds($user);

        $rules = CategoryRule::query()
            ->whereIn('user_id', $memberUserIds)
            ->when(
                ! $includeInactiveRules,
                fn (Builder $query): Builder => $query->where('is_active', true),
            )
            ->when(
                $type !== null,
                fn (Builder $query): Builder => $query->where(function (Builder $typeQuery) use ($type): void {
                    $typeQuery->whereNull('transaction_type')
                        ->orWhere('transaction_type', $type);
                }),
            )
            ->with('category:id,name,system_key,type')
            ->orderByDesc('priority')
            ->orderBy('id')
            ->get()
            ->map(static fn (CategoryRule $rule): array => [
                'id' => (int) $rule->getKey(),
                'category_id' => (int) $rule->category_id,
                'category_name' => $rule->category?->display_name,
                'transaction_type' => $rule->transaction_type,
                'match_text' => $rule->match_text,
                'mcc' => $rule->mcc,
                'priority' => (int) $rule->priority,
                'is_active' => (bool) $rule->is_active,
                'is_mine' => (int) $rule->user_id === (int) $user->getKey(),
            ])
            ->values()
            ->all();

        return Response::structured([
            'categories_count' => count($categories),
            'rules_count' => count($rules),
            'categories' => $categories,
            'rules' => $rules,
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()
                ->enum(['expense', 'income'])
                ->description('Optional category type filter.'),
            'include_inactive_rules' => $schema->boolean()
                ->description('Whether to include disabled category rules. Defaults to false.'),
        ];
    }
}
