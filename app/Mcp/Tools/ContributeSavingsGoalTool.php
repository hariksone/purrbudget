<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Account;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Family\FamilyAccessService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;

#[Name('contribute_savings_goal')]
#[Title('Contribute To Savings Goal')]
#[Description('Adds a contribution to a manual savings goal (or transfers from a source account into an account-linked savings goal). Monobank jars are read-only and cannot be modified.')]
class ContributeSavingsGoalTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private readonly FamilyAccessService $familyAccessService,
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

        $goalId = is_numeric($request->get('goal_id')) ? (int) $request->get('goal_id') : 0;
        $amount = is_numeric($request->get('amount')) ? round((float) $request->get('amount'), 2) : 0.0;

        if ($amount <= 0) {
            return Response::error('Contribution amount must be greater than 0.');
        }

        $goal = SavingsGoal::query()->with('account')->find($goalId);

        if (! $goal instanceof SavingsGoal || ! $this->familyAccessService->canEditSavingsGoal($user, $goal)) {
            return Response::error('Savings goal not found or you do not have permission to edit it.');
        }

        if ($goal->external_source === 'monobank_jar') {
            return Response::error('Monobank jars are synced read-only from the bank and cannot be contributed to via MCP.');
        }

        $sourceAccountId = is_numeric($request->get('source_account_id')) ? (int) $request->get('source_account_id') : null;
        $note = is_string($request->get('note')) ? Str::limit(trim((string) $request->get('note')), 500, '') : null;

        if ($note === '') {
            $note = null;
        }

        $createdTransactionId = null;

        if ($goal->account_id !== null && $goal->account instanceof Account) {
            if ($sourceAccountId === null) {
                return Response::error("This savings goal is linked to account #{$goal->account_id} ({$goal->account->name}). Provide source_account_id to transfer funds into it.");
            }

            if ($sourceAccountId === (int) $goal->account_id) {
                return Response::error('source_account_id must differ from the goal linked account.');
            }

            $sourceAccount = Account::query()->find($sourceAccountId);

            if (! $sourceAccount instanceof Account || ! $this->familyAccessService->canTransactOnAccount($user, $sourceAccount)) {
                return Response::error('Source account not found or you do not have permission to transact on it.');
            }

            if (! $this->familyAccessService->canTransactOnAccount($user, $goal->account)) {
                return Response::error('You do not have permission to transact on the goal linked account.');
            }

            $sourceCurrency = strtoupper((string) $sourceAccount->currency) ?: 'UAH';
            $targetCurrency = strtoupper((string) $goal->account->currency) ?: 'UAH';
            $destinationAmount = null;

            if ($sourceCurrency !== $targetCurrency) {
                $converted = $this->currencyExchangeService->convert($amount, $sourceCurrency, $targetCurrency);

                if ($converted === null || $converted <= 0) {
                    return Response::error("No exchange rate available to convert {$sourceCurrency} -> {$targetCurrency}.");
                }

                $destinationAmount = $converted;
            }

            $transaction = DB::transaction(function () use ($user, $sourceAccount, $goal, $amount, $destinationAmount, $note): Transaction {
                $tx = Transaction::query()->create([
                    'user_id' => $user->getKey(),
                    'created_by' => $user->getKey(),
                    'account_id' => $sourceAccount->getKey(),
                    'transfer_destination_account_id' => $goal->account_id,
                    'type' => 'transfer',
                    'amount' => $amount,
                    'destination_amount' => $destinationAmount,
                    'note' => $note ?? "Goal: {$goal->name}",
                    'exclude_from_analytics' => false,
                    'happened_at' => now()->utc(),
                ]);

                $goal->refresh()->load('account');

                $goal->forceFill([
                    'is_completed' => $goal->effectiveCurrentAmount() >= (float) $goal->target_amount,
                ])->save();

                return $tx;
            });

            $createdTransactionId = (int) $transaction->getKey();
        } else {
            $sourceAccount = null;

            if ($sourceAccountId !== null) {
                $sourceAccount = Account::query()->find($sourceAccountId);

                if (! $sourceAccount instanceof Account || ! $this->familyAccessService->canTransactOnAccount($user, $sourceAccount)) {
                    return Response::error('Source account not found or you do not have permission to transact on it.');
                }
            }

            DB::transaction(function () use ($user, $goal, $sourceAccount, $amount, $note, &$createdTransactionId): void {
                $goalCurrency = $goal->effectiveCurrency();
                $creditAmount = $amount;

                if ($sourceAccount instanceof Account) {
                    $sourceCurrency = strtoupper((string) $sourceAccount->currency) ?: 'UAH';

                    if ($sourceCurrency !== $goalCurrency) {
                        $converted = $this->currencyExchangeService->convert($amount, $sourceCurrency, $goalCurrency);

                        if ($converted !== null && $converted > 0) {
                            $creditAmount = $converted;
                        }
                    }

                    $tx = Transaction::query()->create([
                        'user_id' => $user->getKey(),
                        'created_by' => $user->getKey(),
                        'account_id' => $sourceAccount->getKey(),
                        'type' => 'expense',
                        'amount' => $amount,
                        'note' => $note ?? "Goal: {$goal->name}",
                        'exclude_from_analytics' => true,
                        'happened_at' => now()->utc(),
                    ]);

                    $createdTransactionId = (int) $tx->getKey();
                }

                $newAmount = round((float) $goal->current_amount + $creditAmount, 2);

                $goal->forceFill([
                    'current_amount' => $newAmount,
                    'is_completed' => $newAmount >= (float) $goal->target_amount,
                ])->save();
            });
        }

        $goal->refresh()->load('account');

        return Response::structured([
            'contributed' => true,
            'transaction_id' => $createdTransactionId,
            'goal' => [
                'id' => (int) $goal->getKey(),
                'name' => (string) $goal->name,
                'current_amount' => $goal->effectiveCurrentAmount(),
                'target_amount' => round((float) $goal->target_amount, 2),
                'remaining_amount' => $goal->remainingAmount(),
                'progress_percent' => $goal->progressPercentage(),
                'currency' => $goal->effectiveCurrency(),
                'is_completed' => (bool) $goal->is_completed,
            ],
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'goal_id' => $schema->integer()
                ->description('ID of the savings goal to top up.')
                ->required(),
            'amount' => $schema->number()
                ->min(0.01)
                ->description('Positive contribution amount.')
                ->required(),
            'source_account_id' => $schema->integer()
                ->description('Optional source account ID to deduct/transfer funds from (required for account-linked goals).'),
            'note' => $schema->string()
                ->max(500)
                ->description('Optional note for the recorded transaction when source_account_id is supplied.'),
        ];
    }
}
