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
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Traits\Localizable;

class TelegramBotService
{
    use Localizable;

    public function __construct(
        private readonly TelegramClient $telegramClient,
        private readonly TelegramAuthService $telegramAuthService,
        private readonly UserCategoryService $userCategoryService,
        private readonly BudgetProgressService $budgetProgressService,
        private readonly BudgetReportService $budgetReportService,
        private readonly NotificationDispatchService $notificationDispatchService,
        private readonly CurrencyExchangeService $currencyExchangeService,
    ) {}

    public function pollUpdates(int $timeout = 0, bool $autoDeleteWebhookOnConflict = false): int
    {
        if (! $this->telegramClient->isConfigured()) {
            return 0;
        }

        $offset = Cache::get('telegram:poll_offset');
        $normalizedOffset = is_numeric($offset) ? (int) $offset : null;

        try {
            $updates = $this->telegramClient->getUpdates($normalizedOffset, $timeout);
        } catch (RequestException $exception) {
            if (! $autoDeleteWebhookOnConflict || $exception->response?->status() !== 409) {
                throw $exception;
            }

            $this->telegramClient->deleteWebhook(dropPendingUpdates: false);
            $updates = $this->telegramClient->getUpdates($normalizedOffset, $timeout);
        }

        $processedCount = 0;
        $maxUpdateId = null;

        foreach ($updates as $update) {
            if (! is_array($update)) {
                continue;
            }

            if (isset($update['update_id']) && is_numeric($update['update_id'])) {
                $updateId = (int) $update['update_id'];
                $maxUpdateId = $maxUpdateId === null ? $updateId : max($maxUpdateId, $updateId);
            }

            $this->handleUpdate($update);
            $processedCount++;
        }

        if ($maxUpdateId !== null) {
            Cache::forever('telegram:poll_offset', $maxUpdateId + 1);
        }

        return $processedCount;
    }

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
        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $fromId = isset($from['id']) ? (string) $from['id'] : $chatId;
        $contact = is_array($message['contact'] ?? null) ? $message['contact'] : null;
        $text = trim((string) ($message['text'] ?? ''));

        if (blank($chatId) || blank($fromId)) {
            return;
        }

        if ($contact !== null) {
            $this->handleContactMessage($chatId, $fromId, $from, $contact);

            return;
        }

        if ($text === '') {
            return;
        }

        if (str_starts_with($text, '/start')) {
            $this->handleStartCommand($chatId, $fromId, $from, $text);

            return;
        }

        $user = User::query()
            ->where('telegram_id', $fromId)
            ->orWhere('telegram_chat_id', $chatId)
            ->first();

        if (! $user instanceof User) {
            $this->withLocale($this->resolveGuestLocale($from), function () use ($chatId): void {
                $this->telegramClient->sendMessage($chatId, e(__('budget.telegram.not_linked')));
            });

            return;
        }

        if ($user->telegram_chat_id !== $chatId) {
            $user->forceFill(['telegram_chat_id' => $chatId])->saveQuietly();
        }

        $command = mb_strtolower(strtok($text, ' ') ?: '', 'UTF-8');

        $this->withLocale($user->preferredLocale(), function () use ($command, $user, $chatId, $text): void {
            match ($command) {
                '/help' => $this->telegramClient->sendMessage($chatId, $this->helpMessage()),
                '/balance' => $this->handleBalanceCommand($user, $chatId),
                '/budgets' => $this->handleBudgetsCommand($user, $chatId),
                '/report' => $this->handleReportCommand($user, $chatId),
                default => $this->handleQuickTransaction($user, $chatId, $text),
            };
        });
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

    /**
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $contact
     */
    private function handleContactMessage(string $chatId, string $fromId, array $from, array $contact): void
    {
        $guestLocale = $this->resolveGuestLocale(
            $from,
            $this->telegramAuthService->pendingPhoneRegistrationLocale($fromId),
        );
        $contactUserId = isset($contact['user_id']) ? (string) $contact['user_id'] : null;

        if ($contactUserId !== $fromId) {
            $this->withLocale($guestLocale, function () use ($chatId): void {
                $this->telegramClient->sendMessage($chatId, e(__('budget.telegram.share_own_phone_only')));
            });

            return;
        }

        $phone = $this->telegramAuthService->normalizePhone(
            isset($contact['phone_number']) ? (string) $contact['phone_number'] : null,
        );

        if ($phone === null) {
            $this->withLocale($guestLocale, function () use ($chatId): void {
                $this->telegramClient->sendMessage($chatId, e(__('budget.telegram.share_own_phone_only')));
            });

            return;
        }

        $pending = $this->telegramAuthService->pullPendingPhoneRegistration($fromId);

        if (! is_array($pending) || blank($pending['token'] ?? null)) {
            $this->withLocale($guestLocale, function () use ($chatId): void {
                $this->telegramClient->sendMessage(
                    $chatId,
                    e(__('budget.telegram.login_link_expired')),
                    replyMarkup: ['remove_keyboard' => true],
                );
            });

            return;
        }

        $pendingLocale = $this->resolveGuestLocale(
            $from,
            isset($pending['locale']) ? (string) $pending['locale'] : null,
        );

        $user = $this->telegramAuthService->approveLoginToken((string) $pending['token'], [
            'id' => $fromId,
            'chat_id' => $chatId,
            'username' => $from['username'] ?? ($pending['username'] ?? null),
            'first_name' => $contact['first_name'] ?? ($from['first_name'] ?? ($pending['first_name'] ?? null)),
            'last_name' => $contact['last_name'] ?? ($from['last_name'] ?? ($pending['last_name'] ?? null)),
            'phone' => $phone,
            'locale' => $pendingLocale,
        ]);

        if (! $user instanceof User) {
            $this->withLocale($pendingLocale, function () use ($chatId): void {
                $this->telegramClient->sendMessage(
                    $chatId,
                    e(__('budget.telegram.login_link_expired')),
                    replyMarkup: ['remove_keyboard' => true],
                );
            });

            return;
        }

        $this->withLocale($user->preferredLocale(), function () use ($chatId, $user): void {
            $this->telegramClient->sendMessage(
                $chatId,
                '✅ '.e(__('budget.telegram.bot_login_confirmed', ['name' => $user->name]))."\n\n".$this->helpMessage(),
                replyMarkup: ['remove_keyboard' => true],
            );
        });
    }

    /**
     * @param  array<string, mixed>  $from
     */
    private function handleStartCommand(string $chatId, string $fromId, array $from, string $text): void
    {
        $parts = preg_split('/\s+/', trim($text), 2);
        $argument = $parts[1] ?? '';
        $username = isset($from['username']) ? (string) $from['username'] : null;

        if (str_starts_with($argument, 'login_')) {
            $token = substr($argument, 6);
            $challengeLocale = $this->telegramAuthService->loginChallengeLocale($token);
            $guestLocale = $this->resolveGuestLocale($from, $challengeLocale);

            if (! $this->telegramAuthService->hasPendingLoginChallenge($token)) {
                $this->withLocale($guestLocale, function () use ($chatId): void {
                    $this->telegramClient->sendMessage($chatId, e(__('budget.telegram.login_link_expired')));
                });

                return;
            }

            $existingUser = $this->telegramAuthService->findRegisteredUserByTelegramId($fromId);

            if (! $existingUser instanceof User) {
                $this->telegramAuthService->storePendingPhoneRegistration($fromId, [
                    'token' => $token,
                    'chat_id' => $chatId,
                    'username' => $username,
                    'first_name' => $from['first_name'] ?? null,
                    'last_name' => $from['last_name'] ?? null,
                    'locale' => $guestLocale,
                ]);

                $this->withLocale($guestLocale, function () use ($chatId): void {
                    $this->telegramClient->sendMessage(
                        $chatId,
                        e(__('budget.telegram.request_phone_prompt')),
                        replyMarkup: [
                            'keyboard' => [
                                [
                                    [
                                        'text' => __('budget.telegram.share_phone_button'),
                                        'request_contact' => true,
                                    ],
                                ],
                            ],
                            'resize_keyboard' => true,
                            'one_time_keyboard' => true,
                        ],
                    );
                });

                return;
            }

            $user = $this->telegramAuthService->approveLoginToken($token, [
                'id' => $fromId,
                'chat_id' => $chatId,
                'username' => $username,
                'first_name' => $from['first_name'] ?? null,
                'last_name' => $from['last_name'] ?? null,
            ]);

            if (! $user instanceof User) {
                $this->withLocale($existingUser->preferredLocale(), function () use ($chatId): void {
                    $this->telegramClient->sendMessage($chatId, e(__('budget.telegram.login_link_expired')));
                });

                return;
            }

            $this->withLocale($user->preferredLocale(), function () use ($chatId, $user): void {
                $this->telegramClient->sendMessage(
                    $chatId,
                    '✅ '.e(__('budget.telegram.bot_login_confirmed', ['name' => $user->name])),
                );
            });

            return;
        }

        if (str_starts_with($argument, 'link_')) {
            $token = substr($argument, 5);
            $user = $this->telegramAuthService->consumeDeepLinkToken($token);

            if (! $user instanceof User) {
                $this->withLocale($this->resolveGuestLocale($from), function () use ($chatId): void {
                    $this->telegramClient->sendMessage($chatId, e(__('budget.telegram.link_expired')));
                });

                return;
            }

            $linked = $this->telegramAuthService->linkToUser($user, [
                'id' => $fromId,
                'username' => $username,
                'chat_id' => $chatId,
            ]);

            $this->withLocale($user->preferredLocale(), function () use ($linked, $chatId, $user): void {
                if (! $linked) {
                    $this->telegramClient->sendMessage($chatId, e(__('budget.telegram.already_linked_body')));

                    return;
                }

                $this->telegramClient->sendMessage(
                    $chatId,
                    '✅ '.e(__('budget.telegram.bot_linked_welcome', ['name' => $user->name]))."\n\n".$this->helpMessage(),
                );
            });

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

            $this->withLocale($user->preferredLocale(), function () use ($chatId): void {
                $this->telegramClient->sendMessage($chatId, $this->helpMessage());
            });

            return;
        }

        $this->withLocale($this->resolveGuestLocale($from), function () use ($chatId): void {
            $this->telegramClient->sendMessage($chatId, e(__('budget.telegram.not_linked')));
        });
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
        $timezone = $user->preferredTimezone();
        $from = now($timezone)->startOfMonth()->utc();
        $to = now($timezone)->endOfDay()->utc();
        $summary = $this->budgetReportService->buildSummary($user, $from, $to);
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
            '• <code>'.e(__('budget.telegram.help_example_expense')).'</code> — '.e(__('budget.transaction_types.expense')),
            '• <code>'.e(__('budget.telegram.help_example_income')).'</code> — '.e(__('budget.transaction_types.income')),
            '',
            e(__('budget.telegram.help_commands')),
            '• /balance — '.e(__('budget.accounts.plural')),
            '• /budgets — '.e(__('budget.budgets.plural')),
            '• /report — '.e(__('budget.reports.short_label')),
        ]);
    }

    /**
     * @param  array<string, mixed>  $from
     */
    private function resolveGuestLocale(array $from, ?string $preferredLocale = null): string
    {
        return User::normalizeLocale($preferredLocale)
            ?? User::normalizeLocale(isset($from['language_code']) ? (string) $from['language_code'] : null)
            ?? User::normalizeLocale((string) config('app.locale', 'uk'))
            ?? 'uk';
    }
}
