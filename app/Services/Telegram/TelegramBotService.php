<?php

namespace App\Services\Telegram;

use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budgets\BudgetProgressService;
use App\Services\Categories\UserCategoryService;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Reports\BudgetReportService;
use App\Services\Reports\NotificationDispatchService;
use App\Support\MoneyFormatter;

class TelegramBotService
{
    public function __construct(
        private readonly TelegramClient $telegramClient,
        private readonly TelegramAuthService $telegramAuthService,
        private readonly UserCategoryService $userCategoryService,
        private readonly BudgetProgressService $budgetProgressService,
        private readonly BudgetReportService $budgetReportService,
        private readonly NotificationDispatchService $notificationDispatchService,
        private readonly CurrencyExchangeService $currencyExchangeService,
    ) {}

    /**
     * @param  array<string, mixed>  $update
     */
    public function handleUpdate(array $update): void
    {
        $message = $update['message'] ?? null;

        if (! is_array($message)) {
            return;
        }

        $chatId = isset($message['chat']['id']) ? (string) $message['chat']['id'] : null;
        $fromId = isset($message['from']['id']) ? (string) $message['from']['id'] : $chatId;
        $username = isset($message['from']['username']) ? (string) $message['from']['username'] : null;
        $text = trim((string) ($message['text'] ?? ''));

        if (blank($chatId) || blank($fromId) || $text === '') {
            return;
        }

        if (str_starts_with($text, '/start')) {
            $this->handleStartCommand($chatId, $fromId, $username, $text);

            return;
        }

        $user = User::query()
            ->where('telegram_id', $fromId)
            ->orWhere('telegram_chat_id', $chatId)
            ->first();

        if (! $user instanceof User) {
            $this->telegramClient->sendMessage($chatId, e(__('budget.telegram.not_linked')));

            return;
        }

        if ($user->telegram_chat_id !== $chatId) {
            $user->forceFill(['telegram_chat_id' => $chatId])->saveQuietly();
        }

        $command = mb_strtolower(strtok($text, ' ') ?: '', 'UTF-8');

        match ($command) {
            '/help' => $this->telegramClient->sendMessage($chatId, $this->helpMessage()),
            '/balance' => $this->handleBalanceCommand($user, $chatId),
            '/budgets' => $this->handleBudgetsCommand($user, $chatId),
            '/report' => $this->handleReportCommand($user, $chatId),
            default => $this->handleQuickTransaction($user, $chatId, $text),
        };
    }

    /**
     * @return array{type: string, amount: float, note: string}|null
     */
    public function parseQuickTransaction(string $text): ?array
    {
        if (! preg_match('/^([+-])?\s*(\d+(?:[.,]\d{1,2})?)(?:\s+(.+))?$/u', trim($text), $matches)) {
            return null;
        }

        $sign = $matches[1] ?? '';
        $amount = round((float) str_replace(',', '.', $matches[2]), 2);

        if ($amount <= 0) {
            return null;
        }

        return [
            'type' => $sign === '+' ? 'income' : 'expense',
            'amount' => $amount,
            'note' => trim((string) ($matches[3] ?? '')),
        ];
    }

    private function handleStartCommand(string $chatId, string $fromId, ?string $username, string $text): void
    {
        $parts = preg_split('/\s+/', trim($text), 2);
        $argument = $parts[1] ?? '';

        if (str_starts_with($argument, 'link_')) {
            $token = substr($argument, 5);
            $user = $this->telegramAuthService->consumeDeepLinkToken($token);

            if (! $user instanceof User) {
                $this->telegramClient->sendMessage($chatId, e(__('budget.telegram.link_expired')));

                return;
            }

            $linked = $this->telegramAuthService->linkToUser($user, [
                'id' => $fromId,
                'username' => $username,
                'chat_id' => $chatId,
            ]);

            if (! $linked) {
                $this->telegramClient->sendMessage($chatId, e(__('budget.telegram.already_linked_body')));

                return;
            }

            $this->telegramClient->sendMessage(
                $chatId,
                '✅ '.e(__('budget.telegram.bot_linked_welcome', ['name' => $user->name]))."\n\n".$this->helpMessage(),
            );

            return;
        }

        $user = User::query()
            ->where('telegram_id', $fromId)
            ->orWhere('telegram_chat_id', $chatId)
            ->first();

        if ($user instanceof User) {
            if ($user->telegram_chat_id !== $chatId) {
                $user->forceFill(['telegram_chat_id' => $chatId])->saveQuietly();
            }

            $this->telegramClient->sendMessage($chatId, $this->helpMessage());

            return;
        }

        $this->telegramClient->sendMessage($chatId, e(__('budget.telegram.not_linked')));
    }

    private function handleBalanceCommand(User $user, string $chatId): void
    {
        $accounts = Account::query()
            ->where('user_id', $user->getKey())
            ->where('is_archived', false)
            ->orderBy('name')
            ->get();

        if ($accounts->isEmpty()) {
            $this->telegramClient->sendMessage($chatId, e(__('budget.telegram.no_accounts')));

            return;
        }

        $lines = ['<b>'.e(__('budget.accounts.plural')).'</b>', ''];
        $totalsByCurrency = [];

        foreach ($accounts as $account) {
            $currency = strtoupper((string) $account->currency) ?: 'UAH';
            $totalsByCurrency[$currency] = ($totalsByCurrency[$currency] ?? 0.0) + (float) $account->balance;
            $lines[] = '• '.e($account->name).': <b>'.e(MoneyFormatter::format($account->balance, $currency)).'</b>';
        }

        $baseCurrency = $user->preferredBaseCurrency();
        $netWorth = $this->currencyExchangeService->convertTotalsToBaseCurrency($totalsByCurrency, $baseCurrency);

        if ($netWorth !== null) {
            $lines[] = '';
            $lines[] = '💰 '.e(__('budget.dashboard.current_balance')).': <b>'.e(MoneyFormatter::format($netWorth, $baseCurrency)).'</b>';
        }

        $this->telegramClient->sendMessage($chatId, implode("\n", $lines));
    }

    private function handleBudgetsCommand(User $user, string $chatId): void
    {
        $items = $this->budgetProgressService->progressForUser($user);

        if ($items->isEmpty()) {
            $this->telegramClient->sendMessage($chatId, e(__('budget.budgets.widget_empty')));

            return;
        }

        $lines = ['<b>'.e(__('budget.budgets.plural')).'</b>', ''];

        foreach ($items as $item) {
            $icon = match ($item['status']) {
                'exceeded' => '🔴',
                'warning' => '🟡',
                default => '🟢',
            };

            $currency = $item['budget']->currency;
            $lines[] = "{$icon} ".e((string) $item['budget']->category?->display_name).': '
                .e(MoneyFormatter::format($item['spent'], $currency)).' / '
                .e(MoneyFormatter::format($item['limit'], $currency))
                .' ('.number_format((float) $item['percentage'], 0).'%)';
        }

        $this->telegramClient->sendMessage($chatId, implode("\n", $lines));
    }

    private function handleReportCommand(User $user, string $chatId): void
    {
        $summary = $this->budgetReportService->buildSummary($user, now()->startOfMonth(), now()->endOfDay());
        $this->telegramClient->sendMessage($chatId, $this->budgetReportService->formatTelegramMessage($summary));
    }

    private function handleQuickTransaction(User $user, string $chatId, string $text): void
    {
        $parsed = $this->parseQuickTransaction($text);

        if ($parsed === null) {
            $this->telegramClient->sendMessage($chatId, $this->helpMessage());

            return;
        }

        $account = $this->resolveTargetAccount($user);

        if (! $account instanceof Account) {
            $this->telegramClient->sendMessage($chatId, e(__('budget.telegram.no_accounts')));

            return;
        }

        $amountMinor = (int) round($parsed['amount'] * 100);
        $category = $this->userCategoryService->matchMonobankCategory($user, [
            'amount' => $parsed['type'] === 'income' ? $amountMinor : -$amountMinor,
            'description' => $parsed['note'],
        ]);

        $transaction = Transaction::query()->create([
            'user_id' => $user->getKey(),
            'account_id' => $account->getKey(),
            'category_id' => $category?->getKey(),
            'created_by' => $user->getKey(),
            'type' => $parsed['type'],
            'amount' => $parsed['amount'],
            'note' => $parsed['note'] !== '' ? $parsed['note'] : null,
            'happened_at' => now(),
        ]);

        $account->refresh();

        $sign = $parsed['type'] === 'income' ? '+' : '-';
        $lines = [
            '✅ <b>'.e(__('budget.telegram.transaction_saved')).'</b>',
            "{$sign}<b>".e(MoneyFormatter::format($parsed['amount'], $account->currency)).'</b> · '.e($account->name),
            e(__('budget.categories.single')).': '.e($category?->display_name ?? __('budget.categories.without_category')),
        ];

        if ($parsed['note'] !== '') {
            $lines[] = e(__('budget.common.note')).': '.e($parsed['note']);
        }

        $lines[] = e(__('budget.common.balance')).': <b>'.e(MoneyFormatter::format($account->balance, $account->currency)).'</b>';

        $budgetAlert = $this->notificationDispatchService->budgetAlertForTransaction($transaction);

        if ($budgetAlert !== null) {
            $lines[] = '';
            $lines[] = e($budgetAlert);
        }

        $this->telegramClient->sendMessage($chatId, implode("\n", $lines));
    }

    private function resolveTargetAccount(User $user): ?Account
    {
        if ($user->telegram_default_account_id !== null) {
            $defaultAccount = Account::query()
                ->where('user_id', $user->getKey())
                ->whereKey($user->telegram_default_account_id)
                ->first();

            if ($defaultAccount instanceof Account) {
                return $defaultAccount;
            }
        }

        $manualAccount = Account::query()
            ->where('user_id', $user->getKey())
            ->where('is_archived', false)
            ->whereNull('sync_source')
            ->orderBy('id')
            ->first();

        if ($manualAccount instanceof Account) {
            return $manualAccount;
        }

        return Account::query()
            ->where('user_id', $user->getKey())
            ->where('is_archived', false)
            ->orderBy('id')
            ->first();
    }

    private function helpMessage(): string
    {
        return implode("\n", [
            '<b>'.e(__('budget.telegram.help_title')).'</b>',
            '',
            e(__('budget.telegram.help_quick_add')),
            '• <code>150 кава</code> — '.e(__('budget.transaction_types.expense')),
            '• <code>+5000 фріланс</code> — '.e(__('budget.transaction_types.income')),
            '',
            e(__('budget.telegram.help_commands')),
            '• /balance — '.e(__('budget.accounts.plural')),
            '• /budgets — '.e(__('budget.budgets.plural')),
            '• /report — '.e(__('budget.reports.short_label')),
        ]);
    }
}
