<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\RecurringTransaction;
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

#[Name('list_recurring_transactions')]
#[Title('List Recurring Transactions')]
#[Description('Lists scheduled recurring expenses, incomes, and transfers with their next run date, frequency, amount, and account.')]
#[IsReadOnly]
#[IsIdempotent]
class ListRecurringTransactionsTool extends Tool
{
    use AuthorizesMcpRequests;

    public function handle(Request $request): Response|ResponseFactory
    {
        $user = $this->resolveUser($request);

        if ($user === null) {
            return Response::error('Unauthenticated request.');
        }

        $timezone = $user->preferredTimezone();
        $onlyActive = (bool) $request->get('only_active', true);
        $daysAhead = is_numeric($request->get('days_ahead')) ? max(1, min(365, (int) $request->get('days_ahead'))) : null;

        $cutoffDate = $daysAhead !== null
            ? now($timezone)->startOfDay()->addDays($daysAhead)->toDateString()
            : null;

        $items = RecurringTransaction::query()
            ->where('user_id', $user->getKey())
            ->when(
                $onlyActive,
                fn (Builder $query): Builder => $query->where('is_active', true),
            )
            ->when(
                $cutoffDate !== null,
                fn (Builder $query): Builder => $query->whereDate('next_run_at', '<=', $cutoffDate),
            )
            ->with([
                'account:id,name,currency',
                'transferDestinationAccount:id,name,currency',
                'category:id,name,system_key',
            ])
            ->orderBy('next_run_at')
            ->orderBy('name')
            ->get()
            ->map(static fn (RecurringTransaction $item): array => [
                'id' => (int) $item->getKey(),
                'name' => (string) $item->name,
                'type' => (string) $item->type,
                'amount' => round((float) $item->amount, 2),
                'currency' => strtoupper((string) ($item->account?->currency ?: 'UAH')),
                'frequency' => (string) $item->frequency,
                'interval' => (int) $item->interval,
                'next_run_at' => $item->next_run_at?->toDateString(),
                'last_run_at' => $item->last_run_at?->copy()->timezone($timezone)->toIso8601String(),
                'auto_create' => (bool) $item->auto_create,
                'is_active' => (bool) $item->is_active,
                'note' => $item->note,
                'account' => $item->account !== null ? [
                    'id' => (int) $item->account->getKey(),
                    'name' => (string) $item->account->name,
                    'currency' => strtoupper((string) $item->account->currency),
                ] : null,
                'destination_account' => $item->transferDestinationAccount !== null ? [
                    'id' => (int) $item->transferDestinationAccount->getKey(),
                    'name' => (string) $item->transferDestinationAccount->name,
                    'currency' => strtoupper((string) $item->transferDestinationAccount->currency),
                ] : null,
                'category' => $item->category !== null ? [
                    'id' => (int) $item->category->getKey(),
                    'name' => $item->category->display_name,
                ] : null,
            ])
            ->values()
            ->all();

        return Response::structured([
            'count' => count($items),
            'recurring_transactions' => $items,
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'only_active' => $schema->boolean()
                ->description('Return only active recurring templates. Defaults to true.'),
            'days_ahead' => $schema->integer()
                ->min(1)
                ->max(365)
                ->description('Optional window in days to show only payments scheduled up to N days from today.'),
        ];
    }
}
