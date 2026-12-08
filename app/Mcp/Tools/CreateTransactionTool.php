<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Services\Categories\UserCategoryService;
use App\Services\Currency\CurrencyExchangeService;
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

#[Name('create_transaction')]
#[Title('Create Transaction')]
#[Description('Creates an expense, income, or transfer transaction on a writable account. Auto-categorizes expenses/incomes when category_id is omitted and note is provided.')]
class CreateTransactionTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private readonly FamilyAccessService $familyAccessService,
        private readonly UserCategoryService $userCategoryService,
        private readonly CurrencyExchangeService $currencyExchangeService,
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

        $type = is_string($request->get('type')) ? strtolower(trim((string) $request->get('type'))) : '';

        if (! in_array($type, ['expense', 'income', 'transfer'], true)) {
            return Response::error('Invalid transaction type. Expected one of: expense, income, transfer.');
        }

        $amount = is_numeric($request->get('amount')) ? round((float) $request->get('amount'), 2) : 0.0;

        if ($amount <= 0) {
            return Response::error('Amount must be greater than 0.');
        }

        $accountId = is_numeric($request->get('account_id')) ? (int) $request->get('account_id') : 0;
        $account = Account::query()->find($accountId);

        if (! $account instanceof Account || ! $this->familyAccessService->canTransactOnAccount($user, $account)) {
            return Response::error('Source account not found or you do not have permission to create transactions on it.');
        }

        if ($account->is_archived) {
            return Response::error('Cannot create transactions on an archived account.');
        }

        $destinationAccount = null;
        $destinationAmount = null;
        $category = null;

        if ($type === 'transfer') {
            $destinationAccountId = is_numeric($request->get('destination_account_id'))
                ? (int) $request->get('destination_account_id')
                : 0;

            if ($destinationAccountId <= 0 || $destinationAccountId === (int) $account->getKey()) {
                return Response::error('Transfers require a valid destination_account_id different from account_id.');
            }

            $destinationAccount = Account::query()->find($destinationAccountId);

            if (! $destinationAccount instanceof Account || ! $this->familyAccessService->canTransactOnAccount($user, $destinationAccount)) {
                return Response::error('Destination account not found or you do not have permission to transact on it.');
            }

            if ($destinationAccount->is_archived) {
                return Response::error('Cannot transfer to an archived account.');
            }

            $sourceCurrency = strtoupper((string) $account->currency) ?: 'UAH';
            $destinationCurrency = strtoupper((string) $destinationAccount->currency) ?: 'UAH';

            if ($sourceCurrency !== $destinationCurrency) {
                $providedDestAmount = is_numeric($request->get('destination_amount'))
                    ? round((float) $request->get('destination_amount'), 2)
                    : null;

                if ($providedDestAmount !== null && $providedDestAmount > 0) {
                    $destinationAmount = $providedDestAmount;
                } else {
                    $converted = $this->currencyExchangeService->convert($amount, $sourceCurrency, $destinationCurrency);

                    if ($converted === null || $converted <= 0) {
                        return Response::error("Cross-currency transfer ({$sourceCurrency} -> {$destinationCurrency}) requires destination_amount because no exchange rate is available.");
                    }

                    $destinationAmount = $converted;
                }
            }
        } else {
            $categoryId = is_numeric($request->get('category_id')) ? (int) $request->get('category_id') : null;
            $memberUserIds = $this->familyAccessService->familyMemberUserIds($user);

            if ($categoryId !== null) {
                $foundCategory = Category::query()
                    ->whereKey($categoryId)
                    ->whereIn('user_id', $memberUserIds)
                    ->first();

                if (! $foundCategory instanceof Category) {
                    return Response::error('Selected category was not found.');
                }

                if ($foundCategory->type !== $type) {
                    return Response::error("Category type mismatch: category [{$foundCategory->display_name}] is [{$foundCategory->type}], expected [{$type}].");
                }

                $category = $this->familyAccessService->resolveEquivalentCategoryForOwner(
                    (int) $user->getKey(),
                    $foundCategory,
                );
            } elseif (is_string($request->get('note')) && trim((string) $request->get('note')) !== '') {
                $signedMinorUnits = $type === 'income'
                    ? (int) round($amount * 100)
                    : -(int) round($amount * 100);

                $category = $this->userCategoryService->matchMonobankCategory($user, [
                    'amount' => $signedMinorUnits,
                    'description' => trim((string) $request->get('note')),
                ]);
            }
        }

        $timezone = $user->preferredTimezone();
        $happenedAtInput = is_string($request->get('happened_at')) ? trim((string) $request->get('happened_at')) : '';

        try {
            $happenedAtUtc = $happenedAtInput !== ''
                ? Carbon::parse($happenedAtInput, $timezone)->utc()
                : now()->utc();
        } catch (\Throwable) {
            return Response::error('Invalid happened_at datetime format. Use ISO 8601 or YYYY-MM-DD HH:MM.');
        }

        $note = is_string($request->get('note')) ? Str::limit(trim((string) $request->get('note')), 500, '') : null;

        if ($note === '') {
            $note = null;
        }

        $excludeFromAnalytics = (bool) $request->get('exclude_from_analytics', false);

        $transaction = Transaction::query()->create([
            'user_id' => $user->getKey(),
            'created_by' => $user->getKey(),
            'account_id' => $account->getKey(),
            'transfer_destination_account_id' => $destinationAccount?->getKey(),
            'category_id' => $category?->getKey(),
            'type' => $type,
            'amount' => $amount,
            'destination_amount' => $destinationAmount,
            'note' => $note,
            'exclude_from_analytics' => $excludeFromAnalytics,
            'happened_at' => $happenedAtUtc,
        ]);

        $transaction->load(['account', 'transferDestinationAccount', 'category']);

        return Response::structured([
            'created' => true,
            'transaction' => [
                'id' => (int) $transaction->getKey(),
                'type' => (string) $transaction->type,
                'amount' => round((float) $transaction->amount, 2),
                'currency' => strtoupper((string) ($transaction->account?->currency ?: 'UAH')),
                'destination_amount' => $transaction->destination_amount !== null ? round((float) $transaction->destination_amount, 2) : null,
                'destination_currency' => $transaction->transferDestinationAccount !== null
                    ? strtoupper((string) $transaction->transferDestinationAccount->currency)
                    : null,
                'account_id' => (int) $transaction->account_id,
                'account_name' => $transaction->account?->name,
                'destination_account_id' => $transaction->transfer_destination_account_id !== null
                    ? (int) $transaction->transfer_destination_account_id
                    : null,
                'destination_account_name' => $transaction->transferDestinationAccount?->name,
                'category_id' => $transaction->category_id !== null ? (int) $transaction->category_id : null,
                'category_name' => $transaction->category?->display_name,
                'note' => $transaction->note,
                'exclude_from_analytics' => (bool) $transaction->exclude_from_analytics,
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
            'type' => $schema->string()
                ->enum(['expense', 'income', 'transfer'])
                ->description('Transaction type.')
                ->required(),
            'amount' => $schema->number()
                ->min(0.01)
                ->description('Positive transaction amount in the source account currency.')
                ->required(),
            'account_id' => $schema->integer()
                ->description('Source account ID (use list_accounts to find writable accounts).')
                ->required(),
            'destination_account_id' => $schema->integer()
                ->description('Required when type is "transfer": destination account ID.'),
            'destination_amount' => $schema->number()
                ->min(0.01)
                ->description('Optional credited amount for cross-currency transfers (auto-converted via exchange rates if omitted).'),
            'category_id' => $schema->integer()
                ->description('Optional category ID for expense/income. Auto-detected from rules/note if omitted.'),
            'note' => $schema->string()
                ->max(500)
                ->description('Optional merchant or transaction description.'),
            'happened_at' => $schema->string()
                ->description('Optional datetime (ISO 8601 or YYYY-MM-DD HH:MM in user timezone). Defaults to now.'),
            'exclude_from_analytics' => $schema->boolean()
                ->description('Exclude this transaction from income/expense analytics and budgets. Defaults to false.'),
        ];
    }
}
