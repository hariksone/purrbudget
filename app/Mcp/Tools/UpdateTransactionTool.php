<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Category;
use App\Models\Transaction;
use App\Services\Family\FamilyAccessService;
use Carbon\Carbon;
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

#[Name('update_transaction')]
#[Title('Update Transaction')]
#[Description('Updates an existing transaction. For bank-synced Monobank transactions, only category_id, note, and exclude_from_analytics can be changed; amount and happened_at are locked.')]
class UpdateTransactionTool extends Tool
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

        $transactionId = is_numeric($request->get('transaction_id')) ? (int) $request->get('transaction_id') : 0;
        $transaction = Transaction::query()
            ->with(['account', 'transferDestinationAccount', 'category'])
            ->find($transactionId);

        if (! $transaction instanceof Transaction || ! $this->familyAccessService->canEditTransaction($user, $transaction)) {
            return Response::error('Transaction not found or you do not have permission to edit it.');
        }

        $isMonobank = $transaction->external_source === 'monobank';
        $arguments = $request->all();

        if ($isMonobank && (array_key_exists('amount', $arguments) || array_key_exists('happened_at', $arguments))) {
            return Response::error('Monobank-synced transactions lock amount and happened_at. Only category_id, note, and exclude_from_analytics can be updated.');
        }

        $updates = [];

        if (array_key_exists('category_id', $arguments)) {
            if ($transaction->type === 'transfer') {
                return Response::error('Transfer transactions do not support categories.');
            }

            $rawCategoryId = $arguments['category_id'];

            if ($rawCategoryId === null || $rawCategoryId === '') {
                $updates['category_id'] = null;
            } elseif (is_numeric($rawCategoryId)) {
                $memberUserIds = $this->familyAccessService->familyMemberUserIds($user);
                $category = Category::query()
                    ->whereKey((int) $rawCategoryId)
                    ->whereIn('user_id', $memberUserIds)
                    ->first();

                if (! $category instanceof Category) {
                    return Response::error('Category not found.');
                }

                if ($category->type !== $transaction->type) {
                    return Response::error("Category type mismatch: category [{$category->display_name}] is [{$category->type}], expected [{$transaction->type}].");
                }

                $resolvedCategory = $this->familyAccessService->resolveEquivalentCategoryForOwner(
                    (int) $transaction->user_id,
                    $category,
                );

                $updates['category_id'] = $resolvedCategory->getKey();
            } else {
                return Response::error('Invalid category_id value.');
            }
        }

        if (array_key_exists('note', $arguments)) {
            $note = is_string($arguments['note']) ? Str::limit(trim($arguments['note']), 500, '') : null;
            $updates['note'] = $note === '' ? null : $note;
        }

        if (array_key_exists('exclude_from_analytics', $arguments)) {
            $updates['exclude_from_analytics'] = (bool) $arguments['exclude_from_analytics'];
        }

        if (! $isMonobank && array_key_exists('amount', $arguments)) {
            $amount = is_numeric($arguments['amount']) ? round((float) $arguments['amount'], 2) : 0.0;

            if ($amount <= 0) {
                return Response::error('Amount must be greater than 0.');
            }

            $updates['amount'] = $amount;
        }

        $timezone = $user->preferredTimezone();

        if (! $isMonobank && array_key_exists('happened_at', $arguments)) {
            if (! is_string($arguments['happened_at']) || trim($arguments['happened_at']) === '') {
                return Response::error('Invalid happened_at value.');
            }

            try {
                $updates['happened_at'] = Carbon::parse(trim($arguments['happened_at']), $timezone)->utc();
            } catch (\Throwable) {
                return Response::error('Invalid happened_at datetime format. Use ISO 8601 or YYYY-MM-DD HH:MM.');
            }
        }

        if ($updates === []) {
            return Response::error('No editable fields were provided.');
        }

        $transaction->fill($updates);
        $transaction->save();
        $transaction->refresh()->load(['account', 'transferDestinationAccount', 'category']);

        return Response::structured([
            'updated' => true,
            'transaction' => [
                'id' => (int) $transaction->getKey(),
                'type' => (string) $transaction->type,
                'amount' => round((float) $transaction->amount, 2),
                'currency' => strtoupper((string) ($transaction->account?->currency ?: 'UAH')),
                'category_id' => $transaction->category_id !== null ? (int) $transaction->category_id : null,
                'category_name' => $transaction->category?->display_name,
                'note' => $transaction->note,
                'exclude_from_analytics' => (bool) $transaction->exclude_from_analytics,
                'is_monobank' => $isMonobank,
                'happened_at' => $transaction->happened_at?->copy()->timezone($timezone)->toIso8601String(),
            ],
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'transaction_id' => $schema->integer()
                ->description('ID of the transaction to update.')
                ->required(),
            'category_id' => $schema->integer()
                ->nullable()
                ->description('New category ID (expense/income only), or null to clear category.'),
            'note' => $schema->string()
                ->nullable()
                ->max(500)
                ->description('Updated note/description, or null to clear.'),
            'exclude_from_analytics' => $schema->boolean()
                ->description('Whether to exclude this transaction from analytics and budgets.'),
            'amount' => $schema->number()
                ->min(0.01)
                ->description('Updated positive amount (manual transactions only; rejected for Monobank transactions).'),
            'happened_at' => $schema->string()
                ->description('Updated datetime in user timezone (manual transactions only; rejected for Monobank transactions).'),
        ];
    }
}
