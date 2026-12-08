<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\SavingsGoal;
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

#[Name('list_savings_goals')]
#[Title('List Savings Goals')]
#[Description('Lists manual savings goals and synced Monobank jars with current balance, target amount, remaining amount, progress percentage, and target date.')]
#[IsReadOnly]
#[IsIdempotent]
class ListSavingsGoalsTool extends Tool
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

        $scope = $this->normalizeScope($request->get('scope'));
        $includeCompleted = (bool) $request->get('include_completed', true);
        $timezone = $user->preferredTimezone();

        $goals = $this->familyAccessService
            ->accessibleSavingsGoalsQuery($user, $scope)
            ->when(
                ! $includeCompleted,
                fn (Builder $query): Builder => $query->where('savings_goals.is_completed', false),
            )
            ->with('account:id,name,currency,balance')
            ->orderBy('savings_goals.is_completed')
            ->orderBy('savings_goals.target_date')
            ->orderBy('savings_goals.name')
            ->get();

        $items = $goals->map(function (SavingsGoal $goal) use ($user, $timezone): array {
            $isMonobankJar = $goal->external_source === 'monobank_jar';

            return [
                'id' => (int) $goal->getKey(),
                'name' => (string) $goal->name,
                'current_amount' => $goal->effectiveCurrentAmount(),
                'target_amount' => round((float) $goal->target_amount, 2),
                'remaining_amount' => $goal->remainingAmount(),
                'progress_percent' => $goal->progressPercentage(),
                'currency' => $goal->effectiveCurrency(),
                'target_date' => $goal->target_date?->toDateString(),
                'is_completed' => (bool) $goal->is_completed,
                'external_source' => $goal->external_source,
                'is_monobank_jar' => $isMonobankJar,
                'last_synced_at' => $goal->last_synced_at?->copy()->timezone($timezone)->toIso8601String(),
                'linked_account' => $goal->account !== null ? [
                    'id' => (int) $goal->account->getKey(),
                    'name' => (string) $goal->account->name,
                    'currency' => strtoupper((string) $goal->account->currency),
                ] : null,
                'is_family_shared' => $goal->family_id !== null,
                'can_edit' => ! $isMonobankJar && $this->familyAccessService->canEditSavingsGoal($user, $goal),
            ];
        })->values()->all();

        return Response::structured([
            'scope' => $scope,
            'count' => count($items),
            'goals' => $items,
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
                ->description('Filter goals by ownership: all, mine, or family. Defaults to all.'),
            'include_completed' => $schema->boolean()
                ->description('Whether to include completed goals. Defaults to true.'),
        ];
    }
}
