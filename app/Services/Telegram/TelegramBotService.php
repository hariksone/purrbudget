<?php

namespace App\Services\Telegram;

use App\Models\Account;
use App\Models\Category;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budgets\BudgetProgressService;
use App\Services\Categories\UserCategoryService;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Family\FamilyAccessService;
use App\Services\Reports\BudgetReportService;
use App\Services\Reports\NotificationDispatchService;
use App\Support\MoneyFormatter;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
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
        private readonly FamilyAccessService $familyAccessService,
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
        if (is_array($update['callback_query'] ?? null)) {
            $this->handleCallbackQuery($update['callback_query']);

            return;
        }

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

        $command = $this->resolveCommand($text);

        $this->withLocale($user->preferredLocale(), function () use ($command, $user, $chatId, $text): void {
            match ($command) {
                '/help' => $this->telegramClient->sendMessage($chatId, $this->helpMessage(), replyMarkup: $this->mainMenuKeyboard()),
                '/balance' => $this->handleBalanceCommand($user, $chatId),
                '/budgets' => $this->handleBudgetsCommand($user, $chatId),
                '/goals' => $this->handleGoalsCommand($user, $chatId),
                '/last' => $this->handleLastCommand($user, $chatId, $text),
                '/report' => $this->handleReportCommand($user, $chatId),
                '/transfer', 'переказ', 'transfer' => $this->handleTransferCommand($user, $chatId, $text),
                '/goal', 'ціль', 'goal' => $this->handleGoalContributionCommand($user, $chatId, $text),
                default => $this->handleQuickTransaction($user, $chatId, $text),
            };
        });
    }

    /**
     * @return array{type: string, amount: float, note: string, account_query: ?string}|null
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

        [$accountQuery, $cleanNote] = $this->extractFirstAccountTag((string) ($matches[3] ?? ''));

        return [
            'type' => $sign === '+' ? 'income' : 'expense',
            'amount' => $amount,
            'note' => $cleanNote,
            'account_query' => $accountQuery,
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
                replyMarkup: $this->mainMenuKeyboard(),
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
                    replyMarkup: $this->mainMenuKeyboard(),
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
                    replyMarkup: $this->mainMenuKeyboard(),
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
                $this->telegramClient->sendMessage(
                    $chatId,
                    $this->helpMessage(),
                    replyMarkup: $this->mainMenuKeyboard(),
                );
            });

            return;
        }

        $this->withLocale($this->resolveGuestLocale($from), function () use ($chatId): void {
            $this->telegramClient->sendMessage($chatId, e(__('budget.telegram.not_linked')));
        });
    }

    private function handleBalanceCommand(User $user, string $chatId): void
    {
        $accounts = $this->familyAccessService
            ->accessibleAccountsQuery($user, 'all')
            ->where('accounts.is_archived', false)
            ->orderBy('accounts.name')
            ->get();

        if ($accounts->isEmpty()) {
            $this->telegramClient->sendMessage($chatId, e(__('budget.telegram.no_accounts')), replyMarkup: $this->mainMenuKeyboard());

            return;
        }

        $familyName = $this->familyAccessService->membershipFor($user)?->family?->name;
        $lines = ['<b>'.e(__('budget.accounts.plural')).'</b>'];

        if (filled($familyName)) {
            $lines[] = '👨‍👩‍👧 '.e($familyName);
        }

        $lines[] = '';
        $totalsByCurrency = [];

        foreach ($accounts as $account) {
            $currency = strtoupper((string) $account->currency) ?: 'UAH';
            $totalsByCurrency[$currency] = ($totalsByCurrency[$currency] ?? 0.0) + (float) $account->balance;
            $prefix = $account->family_id !== null ? '👨‍👩‍👧 ' : '';
            $lines[] = '• '.$prefix.e($account->name).': <b>'.e(MoneyFormatter::format($account->balance, $currency)).'</b>';
        }

        $baseCurrency = $user->preferredBaseCurrency();
        $netWorth = $this->currencyExchangeService->convertTotalsToBaseCurrency($totalsByCurrency, $baseCurrency);

        if ($netWorth !== null) {
            $lines[] = '';
            $lines[] = '💰 '.e(__('budget.dashboard.current_balance')).': <b>'.e(MoneyFormatter::format($netWorth, $baseCurrency)).'</b>';
        }

        $this->telegramClient->sendMessage($chatId, implode("\n", $lines), replyMarkup: $this->mainMenuKeyboard());
    }

    private function handleBudgetsCommand(User $user, string $chatId): void
    {
        $timezone = $user->preferredTimezone();
        $items = $this->budgetProgressService->progressForUser(
            $user,
            now($timezone)->startOfMonth()->utc(),
            now($timezone)->endOfMonth()->utc(),
        );

        if ($items->isEmpty()) {
            $this->telegramClient->sendMessage($chatId, e(__('budget.budgets.widget_empty')), replyMarkup: $this->mainMenuKeyboard());

            return;
        }

        $familyName = $this->familyAccessService->membershipFor($user)?->family?->name;
        $lines = ['<b>'.e(__('budget.budgets.plural')).'</b>'];

        if (filled($familyName)) {
            $lines[] = '👨‍👩‍👧 '.e($familyName);
        }

        $lines[] = '';

        foreach ($items as $item) {
            $icon = match ($item['status']) {
                'exceeded' => '🔴',
                'warning' => '🟡',
                default => '🟢',
            };

            $currency = $item['budget']->currency;
            $familyPrefix = $item['budget']->family_id !== null ? '👨‍👩‍👧 ' : '';
            $lines[] = "{$icon} {$familyPrefix}".e((string) $item['budget']->category?->display_name).': '
                .e(MoneyFormatter::format($item['spent'], $currency)).' / '
                .e(MoneyFormatter::format($item['limit'], $currency))
                .' ('.number_format((float) $item['percentage'], 0).'%)';
        }

        $this->telegramClient->sendMessage($chatId, implode("\n", $lines), replyMarkup: $this->mainMenuKeyboard());
    }

    private function handleGoalsCommand(User $user, string $chatId): void
    {
        $goals = $this->familyAccessService
            ->accessibleSavingsGoalsQuery($user, 'all')
            ->with('account')
            ->orderBy('savings_goals.is_completed')
            ->orderBy('savings_goals.name')
            ->get();

        if ($goals->isEmpty()) {
            $this->telegramClient->sendMessage($chatId, e(__('budget.savings_goals.widget_empty')), replyMarkup: $this->mainMenuKeyboard());

            return;
        }

        $familyName = $this->familyAccessService->membershipFor($user)?->family?->name;
        $lines = ['<b>'.e(__('budget.savings_goals.plural')).'</b>'];

        if (filled($familyName)) {
            $lines[] = '👨‍👩‍👧 '.e($familyName);
        }

        $lines[] = '';

        foreach ($goals as $goal) {
            /** @var SavingsGoal $goal */
            $current = $goal->effectiveCurrentAmount();
            $target = round((float) $goal->target_amount, 2);
            $currency = $goal->effectiveCurrency();
            $percentage = $goal->progressPercentage();
            $isDone = $goal->is_completed || $percentage >= 100;

            $icon = $isDone ? '✅' : '🎯';
            $familyPrefix = $goal->family_id !== null ? '👨‍👩‍👧 ' : '';
            $lines[] = "{$icon} {$familyPrefix}<b>".e($goal->name).'</b>: '
                .e(MoneyFormatter::format($current, $currency)).' / '
                .e(MoneyFormatter::format($target, $currency))
                .' ('.number_format($percentage, 0).'%)';

            $filledBlocks = (int) round(min(100, max(0, $percentage)) / 10);
            $bar = str_repeat('█', $filledBlocks).str_repeat('░', 10 - $filledBlocks);
            $metaParts = [$bar];

            $remaining = $goal->remainingAmount();

            if (! $isDone && $remaining > 0) {
                $metaParts[] = e(__('budget.savings_goals.left_to_save', [
                    'amount' => MoneyFormatter::format($remaining, $currency),
                ]));
            }

            if ($goal->target_date !== null) {
                $metaParts[] = e(__('budget.savings_goals.target_date_short', [
                    'date' => $goal->target_date->format('d.m.Y'),
                ]));
            }

            $lines[] = implode(' · ', $metaParts);
        }

        $this->telegramClient->sendMessage($chatId, implode("\n", $lines), replyMarkup: $this->mainMenuKeyboard());
    }

    private function handleReportCommand(User $user, string $chatId, string $period = 'month'): void
    {
        $timezone = $user->preferredTimezone();
        $localNow = now($timezone);

        [$from, $to] = match ($period) {
            'today' => [$localNow->copy()->startOfDay()->utc(), $localNow->copy()->endOfDay()->utc()],
            'week' => [$localNow->copy()->subDays(6)->startOfDay()->utc(), $localNow->copy()->endOfDay()->utc()],
            default => [$localNow->copy()->startOfMonth()->utc(), $localNow->copy()->endOfDay()->utc()],
        };

        $summary = $this->budgetReportService->buildSummary($user, $from, $to);
        $this->telegramClient->sendMessage(
            $chatId,
            $this->budgetReportService->formatTelegramMessage($summary),
            replyMarkup: $this->reportInlineKeyboard(),
        );
    }

    private function handleLastCommand(User $user, string $chatId, string $text): void
    {
        $limit = 7;

        if (preg_match('/^\/last(?:@\S+)?\s+(\d+)\b/iu', trim($text), $matches)) {
            $limit = max(1, min(15, (int) $matches[1]));
        }

        $transactions = $this->familyAccessService
            ->accessibleTransactionsQuery($user, 'all')
            ->with(['account', 'transferDestinationAccount', 'category'])
            ->orderByDesc('transactions.happened_at')
            ->orderByDesc('transactions.id')
            ->limit($limit)
            ->get();

        if ($transactions->isEmpty()) {
            $this->telegramClient->sendMessage(
                $chatId,
                e(__('budget.telegram.no_recent_transactions')),
                replyMarkup: $this->mainMenuKeyboard(),
            );

            return;
        }

        $timezone = $user->preferredTimezone();
        $familyName = $this->familyAccessService->membershipFor($user)?->family?->name;
        $lines = ['<b>'.e(__('budget.telegram.recent_title')).'</b>'];

        if (filled($familyName)) {
            $lines[] = '👨‍👩‍👧 '.e($familyName);
        }

        $lines[] = '';

        foreach ($transactions as $transaction) {
            /** @var Transaction $transaction */
            $currency = $transaction->account?->currency ?? $user->preferredBaseCurrency();
            $dateTime = $transaction->happened_at?->copy()->timezone($timezone)->format('d.m H:i') ?? '';

            if ($transaction->type === 'transfer') {
                $fromName = $transaction->account?->name ?? '—';
                $toName = $transaction->transferDestinationAccount?->name ?? '—';
                $amountText = MoneyFormatter::format($transaction->amount, $currency);
                $line = '🔄 <b>'.e($amountText).'</b> · '.e($fromName).' → '.e($toName);

                if (filled($transaction->note)) {
                    $line .= ' · '.e((string) $transaction->note);
                }

                $lines[] = $line.($dateTime !== '' ? ' ('.e($dateTime).')' : '');

                continue;
            }

            $isIncome = $transaction->type === 'income';
            $icon = $isIncome ? '🟢' : '🔴';
            $sign = $isIncome ? '+' : '-';
            $categoryName = $transaction->category?->display_name ?? __('budget.categories.without_category');
            $details = [e($categoryName)];

            if (filled($transaction->note)) {
                $details[] = e(str((string) $transaction->note)->limit(40)->toString());
            }

            $metaParts = array_filter([
                $dateTime !== '' ? e($dateTime) : null,
                $transaction->account instanceof Account ? e($transaction->account->name) : null,
            ]);

            $line = "{$icon} <b>{$sign}".e(MoneyFormatter::format($transaction->amount, $currency)).'</b> · '.implode(' · ', $details);

            if ($metaParts !== []) {
                $line .= ' ('.implode(' · ', $metaParts).')';
            }

            $lines[] = $line;
        }

        $this->telegramClient->sendMessage($chatId, implode("\n", $lines), replyMarkup: $this->mainMenuKeyboard());
    }

    private function handleTransferCommand(User $user, string $chatId, string $text): void
    {
        $parsed = $this->parseTransferCommand($text);

        if ($parsed === null) {
            $this->telegramClient->sendMessage(
                $chatId,
                e(__('budget.telegram.transfer_invalid_format')),
                replyMarkup: $this->mainMenuKeyboard(),
            );

            return;
        }

        $fromAccount = $this->findWritableAccountByQuery($user, $parsed['from_query']);

        if (! $fromAccount instanceof Account) {
            $this->sendAccountNotFoundMessage($user, $chatId, $parsed['from_query']);

            return;
        }

        $toAccount = $this->findWritableAccountByQuery($user, $parsed['to_query']);

        if (! $toAccount instanceof Account) {
            $this->sendAccountNotFoundMessage($user, $chatId, $parsed['to_query']);

            return;
        }

        if ($fromAccount->is($toAccount)) {
            $this->telegramClient->sendMessage(
                $chatId,
                e(__('budget.telegram.transfer_same_account')),
                replyMarkup: $this->mainMenuKeyboard(),
            );

            return;
        }

        $destinationAmount = $parsed['amount'];

        if (strtoupper((string) $fromAccount->currency) !== strtoupper((string) $toAccount->currency)) {
            $converted = $this->currencyExchangeService->convert(
                $parsed['amount'],
                (string) $fromAccount->currency,
                (string) $toAccount->currency,
            );
            $destinationAmount = $converted !== null ? round($converted, 2) : $parsed['amount'];
        }

        $transaction = Transaction::query()->create([
            'user_id' => $fromAccount->user_id,
            'account_id' => $fromAccount->getKey(),
            'transfer_destination_account_id' => $toAccount->getKey(),
            'category_id' => null,
            'created_by' => $user->getKey(),
            'type' => 'transfer',
            'amount' => $parsed['amount'],
            'destination_amount' => $destinationAmount,
            'note' => $parsed['note'] !== '' ? $parsed['note'] : null,
            'happened_at' => now(),
        ]);

        $fromAccount->refresh();
        $toAccount->refresh();

        $amountLine = '<b>'.e(MoneyFormatter::format($parsed['amount'], $fromAccount->currency)).'</b>';

        if (strtoupper((string) $fromAccount->currency) !== strtoupper((string) $toAccount->currency)) {
            $amountLine .= ' → <b>'.e(MoneyFormatter::format($destinationAmount, $toAccount->currency)).'</b>';
        }

        $lines = [
            '🔄 <b>'.e(__('budget.telegram.transfer_saved')).'</b>',
            $amountLine.' · '.e($fromAccount->name).' → '.e($toAccount->name),
        ];

        if ($parsed['note'] !== '') {
            $lines[] = e(__('budget.common.note')).': '.e($parsed['note']);
        }

        $lines[] = e($fromAccount->name).': <b>'.e(MoneyFormatter::format($fromAccount->balance, $fromAccount->currency)).'</b>';
        $lines[] = e($toAccount->name).': <b>'.e(MoneyFormatter::format($toAccount->balance, $toAccount->currency)).'</b>';

        $this->telegramClient->sendMessage(
            $chatId,
            implode("\n", $lines),
            replyMarkup: $this->transactionActionInlineKeyboard($transaction),
        );
    }

    private function handleGoalContributionCommand(User $user, string $chatId, string $text): void
    {
        $parsed = $this->parseGoalContributionCommand($text);

        if ($parsed === null) {
            $this->telegramClient->sendMessage(
                $chatId,
                e(__('budget.telegram.goal_invalid_format')),
                replyMarkup: $this->mainMenuKeyboard(),
            );

            return;
        }

        $editableGoals = $this->familyAccessService
            ->accessibleSavingsGoalsQuery($user, 'all')
            ->with('account')
            ->orderBy('savings_goals.is_completed')
            ->orderBy('savings_goals.name')
            ->get()
            ->filter(fn (SavingsGoal $goal): bool => $this->familyAccessService->canEditSavingsGoal($user, $goal))
            ->values();

        if ($editableGoals->isEmpty()) {
            $this->telegramClient->sendMessage(
                $chatId,
                e(__('budget.telegram.goal_no_editable_goals')),
                replyMarkup: $this->mainMenuKeyboard(),
            );

            return;
        }

        $goal = $this->matchGoalByQuery($editableGoals, $parsed['goal_query']);

        if (! $goal instanceof SavingsGoal) {
            $goalNames = $editableGoals->pluck('name')->take(6)->implode(', ');
            $this->telegramClient->sendMessage(
                $chatId,
                e(__('budget.telegram.goal_not_found', [
                    'query' => $parsed['goal_query'],
                    'goals' => $goalNames,
                ])),
                replyMarkup: $this->mainMenuKeyboard(),
            );

            return;
        }

        if ($goal->external_source === 'monobank_jar') {
            $this->telegramClient->sendMessage(
                $chatId,
                e(__('budget.telegram.goal_monobank_readonly', ['name' => $goal->name])),
                replyMarkup: $this->mainMenuKeyboard(),
            );

            return;
        }

        $sourceAccount = null;

        if ($parsed['account_query'] !== null) {
            $sourceAccount = $this->findWritableAccountByQuery($user, $parsed['account_query']);

            if (! $sourceAccount instanceof Account) {
                $this->sendAccountNotFoundMessage($user, $chatId, $parsed['account_query']);

                return;
            }
        }

        $createdTransaction = null;

        if ($goal->account_id !== null && $goal->account instanceof Account) {
            if (! $sourceAccount instanceof Account) {
                $this->telegramClient->sendMessage(
                    $chatId,
                    e(__('budget.telegram.goal_linked_needs_source', [
                        'name' => $goal->name,
                        'account' => $goal->account->name,
                    ])),
                    replyMarkup: $this->mainMenuKeyboard(),
                );

                return;
            }

            if ($sourceAccount->is($goal->account)) {
                $this->telegramClient->sendMessage(
                    $chatId,
                    e(__('budget.telegram.transfer_same_account')),
                    replyMarkup: $this->mainMenuKeyboard(),
                );

                return;
            }

            $destinationAmount = $parsed['amount'];

            if (strtoupper((string) $sourceAccount->currency) !== strtoupper((string) $goal->account->currency)) {
                $converted = $this->currencyExchangeService->convert(
                    $parsed['amount'],
                    (string) $sourceAccount->currency,
                    (string) $goal->account->currency,
                );
                $destinationAmount = $converted !== null ? round($converted, 2) : $parsed['amount'];
            }

            $createdTransaction = Transaction::query()->create([
                'user_id' => $sourceAccount->user_id,
                'account_id' => $sourceAccount->getKey(),
                'transfer_destination_account_id' => $goal->account->getKey(),
                'category_id' => null,
                'created_by' => $user->getKey(),
                'type' => 'transfer',
                'amount' => $parsed['amount'],
                'destination_amount' => $destinationAmount,
                'note' => $goal->name,
                'happened_at' => now(),
            ]);

            $sourceAccount->refresh();
            $goal->account->refresh();
            $goal->forceFill([
                'is_completed' => (float) $goal->target_amount > 0
                    && $goal->effectiveCurrentAmount() >= (float) $goal->target_amount,
            ])->save();
        } else {
            $goalIncrement = $parsed['amount'];

            if ($sourceAccount instanceof Account) {
                if (strtoupper((string) $sourceAccount->currency) !== $goal->effectiveCurrency()) {
                    $converted = $this->currencyExchangeService->convert(
                        $parsed['amount'],
                        (string) $sourceAccount->currency,
                        $goal->effectiveCurrency(),
                    );
                    $goalIncrement = $converted !== null ? round($converted, 2) : $parsed['amount'];
                }

                $createdTransaction = Transaction::query()->create([
                    'user_id' => $sourceAccount->user_id,
                    'account_id' => $sourceAccount->getKey(),
                    'category_id' => null,
                    'created_by' => $user->getKey(),
                    'type' => 'expense',
                    'amount' => $parsed['amount'],
                    'note' => $goal->name,
                    'happened_at' => now(),
                ]);

                $sourceAccount->refresh();
            }

            $newAmount = round((float) $goal->current_amount + $goalIncrement, 2);
            $targetAmount = (float) $goal->target_amount;

            $goal->forceFill([
                'current_amount' => $newAmount,
                'is_completed' => $targetAmount > 0 && $newAmount >= $targetAmount,
            ])->save();
        }

        $goal->refresh();
        $goal->loadMissing('account');

        $current = $goal->effectiveCurrentAmount();
        $target = round((float) $goal->target_amount, 2);
        $currency = $goal->effectiveCurrency();
        $percentage = $goal->progressPercentage();
        $filledBlocks = (int) round(min(100, max(0, $percentage)) / 10);
        $bar = str_repeat('█', $filledBlocks).str_repeat('░', 10 - $filledBlocks);

        $lines = [
            '🎯 <b>'.e(__('budget.telegram.goal_contributed')).'</b>',
            '<b>'.e($goal->name).'</b>: '.e(MoneyFormatter::format($current, $currency)).' / '.e(MoneyFormatter::format($target, $currency)).' ('.number_format($percentage, 0).'%)',
            $bar,
        ];

        $remaining = $goal->remainingAmount();

        if (! $goal->is_completed && $remaining > 0) {
            $lines[] = e(__('budget.savings_goals.left_to_save', [
                'amount' => MoneyFormatter::format($remaining, $currency),
            ]));
        }

        if ($sourceAccount instanceof Account) {
            $lines[] = e($sourceAccount->name).': <b>'.e(MoneyFormatter::format($sourceAccount->balance, $sourceAccount->currency)).'</b>';
        }

        $this->telegramClient->sendMessage(
            $chatId,
            implode("\n", $lines),
            replyMarkup: $createdTransaction instanceof Transaction && $goal->account_id !== null
                ? $this->transactionActionInlineKeyboard($createdTransaction)
                : $this->mainMenuKeyboard(),
        );
    }

    private function handleQuickTransaction(User $user, string $chatId, string $text): void
    {
        $parsed = $this->parseQuickTransaction($text);

        if ($parsed === null) {
            $this->telegramClient->sendMessage($chatId, $this->helpMessage(), replyMarkup: $this->mainMenuKeyboard());

            return;
        }

        if ($parsed['account_query'] !== null) {
            $account = $this->findWritableAccountByQuery($user, $parsed['account_query']);

            if (! $account instanceof Account) {
                $this->sendAccountNotFoundMessage($user, $chatId, $parsed['account_query']);

                return;
            }
        } else {
            $account = $this->resolveTargetAccount($user);
        }

        if (! $account instanceof Account) {
            $this->telegramClient->sendMessage($chatId, e(__('budget.telegram.no_accounts')), replyMarkup: $this->mainMenuKeyboard());

            return;
        }

        $amountMinor = (int) round($parsed['amount'] * 100);
        $category = $this->userCategoryService->matchMonobankCategory($user, [
            'amount' => $parsed['type'] === 'income' ? $amountMinor : -$amountMinor,
            'description' => $parsed['note'],
        ]);

        $transaction = Transaction::query()->create([
            'user_id' => $account->user_id,
            'account_id' => $account->getKey(),
            'category_id' => $category?->getKey(),
            'created_by' => $user->getKey(),
            'type' => $parsed['type'],
            'amount' => $parsed['amount'],
            'note' => $parsed['note'] !== '' ? $parsed['note'] : null,
            'happened_at' => now(),
        ]);

        $account->refresh();
        $transaction->setRelation('account', $account);
        $transaction->setRelation('category', $category);

        $budgetAlert = $this->notificationDispatchService->budgetAlertForTransaction($transaction, $user);
        $message = $this->formatManualTransactionMessage($transaction, $budgetAlert);

        $this->telegramClient->sendMessage(
            $chatId,
            $message,
            replyMarkup: $this->transactionActionInlineKeyboard($transaction),
        );

        if ($account->family_id !== null) {
            $this->notificationDispatchService->notifyBudgetAlertForTransaction(
                $transaction,
                skipUserId: (int) $user->getKey(),
            );
        }
    }

    private function resolveTargetAccount(User $user): ?Account
    {
        if ($user->telegram_default_account_id !== null) {
            $defaultAccount = $this->familyAccessService
                ->writableAccountsQuery($user)
                ->whereKey($user->telegram_default_account_id)
                ->first();

            if ($defaultAccount instanceof Account) {
                return $defaultAccount;
            }
        }

        $manualAccount = $this->familyAccessService
            ->writableAccountsQuery($user)
            ->where('accounts.is_archived', false)
            ->whereNull('accounts.sync_source')
            ->orderBy('accounts.id')
            ->first();

        if ($manualAccount instanceof Account) {
            return $manualAccount;
        }

        return $this->familyAccessService
            ->writableAccountsQuery($user)
            ->where('accounts.is_archived', false)
            ->orderBy('accounts.id')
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
            '• <code>'.e(__('budget.telegram.help_example_account')).'</code> — '.e(__('budget.telegram.help_example_account_label')),
            '• <code>'.e(__('budget.telegram.help_example_transfer')).'</code> — '.e(__('budget.telegram.help_example_transfer_label')),
            '• <code>'.e(__('budget.telegram.help_example_goal')).'</code> — '.e(__('budget.telegram.help_example_goal_label')),
            '',
            e(__('budget.telegram.help_commands')),
            '• /balance — '.e(__('budget.accounts.plural')),
            '• /budgets — '.e(__('budget.budgets.plural')),
            '• /goals — '.e(__('budget.savings_goals.plural')),
            '• /last — '.e(__('budget.telegram.recent_title')),
            '• /report — '.e(__('budget.reports.short_label')),
        ]);
    }

    /**
     * @param  array<string, mixed>  $callbackQuery
     */
    private function handleCallbackQuery(array $callbackQuery): void
    {
        $callbackQueryId = isset($callbackQuery['id']) ? (string) $callbackQuery['id'] : '';
        $from = is_array($callbackQuery['from'] ?? null) ? $callbackQuery['from'] : [];
        $fromId = isset($from['id']) ? (string) $from['id'] : null;
        $chatId = isset($callbackQuery['message']['chat']['id'])
            ? (string) $callbackQuery['message']['chat']['id']
            : $fromId;
        $messageId = isset($callbackQuery['message']['message_id']) && is_numeric($callbackQuery['message']['message_id'])
            ? (int) $callbackQuery['message']['message_id']
            : null;
        $data = trim((string) ($callbackQuery['data'] ?? ''));

        if ($callbackQueryId === '' || blank($fromId) || blank($chatId) || $data === '') {
            return;
        }

        $user = User::query()
            ->where('telegram_id', $fromId)
            ->orWhere('telegram_chat_id', $chatId)
            ->first();

        if (! $user instanceof User) {
            $this->withLocale($this->resolveGuestLocale($from), function () use ($callbackQueryId): void {
                $this->telegramClient->answerCallbackQuery($callbackQueryId, __('budget.telegram.not_linked'));
            });

            return;
        }

        $this->withLocale($user->preferredLocale(), function () use ($callbackQueryId, $user, $chatId, $messageId, $data): void {
            if (str_starts_with($data, 'report:')) {
                $period = substr($data, 7);
                $this->telegramClient->answerCallbackQuery($callbackQueryId);
                $this->handleReportCommand($user, $chatId, in_array($period, ['today', 'week', 'month'], true) ? $period : 'month');

                return;
            }

            if (preg_match('/^tx:cat:(\d+):(\d+)$/', $data, $matches)) {
                $this->handleCategoryPickerCallback($callbackQueryId, $user, $chatId, $messageId, (int) $matches[1], (int) $matches[2]);

                return;
            }

            if (preg_match('/^tx:setcat:(\d+):(\d+)$/', $data, $matches)) {
                $this->handleSetCategoryCallback($callbackQueryId, $user, $chatId, $messageId, (int) $matches[1], (int) $matches[2]);

                return;
            }

            if (preg_match('/^tx:catcancel:(\d+)$/', $data, $matches)) {
                $this->handleCancelCategoryPickerCallback($callbackQueryId, $user, $chatId, $messageId, (int) $matches[1]);

                return;
            }

            if (str_starts_with($data, 'tx:undo:')) {
                $transactionId = (int) substr($data, 8);
                $transaction = Transaction::query()->with(['account', 'transferDestinationAccount'])->find($transactionId);

                if (
                    ! $transaction instanceof Transaction
                    || $transaction->external_source === 'monobank'
                    || ! $this->familyAccessService->canEditTransaction($user, $transaction)
                ) {
                    $this->telegramClient->answerCallbackQuery(
                        $callbackQueryId,
                        __('budget.telegram.transaction_undo_unavailable'),
                    );

                    return;
                }

                $account = $transaction->account;
                $destinationAccount = $transaction->transferDestinationAccount;
                $transaction->delete();
                $account?->refresh();
                $destinationAccount?->refresh();

                $this->telegramClient->answerCallbackQuery(
                    $callbackQueryId,
                    __('budget.telegram.transaction_undone'),
                );

                $lines = ['↩️ '.e(__('budget.telegram.transaction_undone'))];

                if ($account instanceof Account) {
                    $lines[] = e($account->name).': <b>'.e(MoneyFormatter::format($account->balance, $account->currency)).'</b>';
                }

                if ($destinationAccount instanceof Account) {
                    $lines[] = e($destinationAccount->name).': <b>'.e(MoneyFormatter::format($destinationAccount->balance, $destinationAccount->currency)).'</b>';
                }

                $this->telegramClient->sendMessage(
                    $chatId,
                    implode("\n", $lines),
                    replyMarkup: $this->mainMenuKeyboard(),
                );

                return;
            }

            $this->telegramClient->answerCallbackQuery($callbackQueryId);
        });
    }

    private function handleCategoryPickerCallback(
        string $callbackQueryId,
        User $user,
        string $chatId,
        ?int $messageId,
        int $transactionId,
        int $page,
    ): void {
        $transaction = Transaction::query()->with(['account', 'category'])->find($transactionId);

        if (
            ! $transaction instanceof Transaction
            || ! in_array($transaction->type, ['expense', 'income'], true)
            || ! $this->familyAccessService->canEditTransaction($user, $transaction)
        ) {
            $this->telegramClient->answerCallbackQuery(
                $callbackQueryId,
                __('budget.telegram.category_update_unavailable'),
            );

            return;
        }

        $categories = Category::query()
            ->where('user_id', $transaction->user_id)
            ->where('type', $transaction->type)
            ->get()
            ->sortBy(fn (Category $category): string => mb_strtolower($category->display_name, 'UTF-8'))
            ->values();

        if ($categories->isEmpty()) {
            $this->telegramClient->answerCallbackQuery(
                $callbackQueryId,
                __('budget.telegram.category_update_unavailable'),
            );

            return;
        }

        $perPage = 8;
        $maxPage = max(0, (int) ceil($categories->count() / $perPage) - 1);
        $currentPage = max(0, min($page, $maxPage));
        $slice = $categories->slice($currentPage * $perPage, $perPage)->values();

        $rows = [];

        foreach ($slice->chunk(2) as $chunk) {
            $row = [];

            foreach ($chunk as $category) {
                /** @var Category $category */
                $prefix = (int) $transaction->category_id === (int) $category->getKey() ? '✓ ' : '';
                $row[] = [
                    'text' => $prefix.$category->display_name,
                    'callback_data' => "tx:setcat:{$transactionId}:{$category->getKey()}",
                ];
            }

            $rows[] = $row;
        }

        $navRow = [];

        if ($currentPage > 0) {
            $navRow[] = [
                'text' => __('budget.telegram.btn_prev_page'),
                'callback_data' => "tx:cat:{$transactionId}:".($currentPage - 1),
            ];
        }

        if ($currentPage < $maxPage) {
            $navRow[] = [
                'text' => __('budget.telegram.btn_next_page'),
                'callback_data' => "tx:cat:{$transactionId}:".($currentPage + 1),
            ];
        }

        $navRow[] = [
            'text' => __('budget.telegram.btn_cancel'),
            'callback_data' => "tx:catcancel:{$transactionId}",
        ];
        $rows[] = $navRow;

        $this->telegramClient->answerCallbackQuery($callbackQueryId);

        $text = $this->formatTransactionCardMessage($transaction)."\n\n🏷 ".e(__('budget.telegram.choose_category_prompt'));
        $replyMarkup = ['inline_keyboard' => $rows];

        if ($messageId !== null) {
            $this->telegramClient->editMessageText($chatId, $messageId, $text, replyMarkup: $replyMarkup);
        } else {
            $this->telegramClient->sendMessage($chatId, $text, replyMarkup: $replyMarkup);
        }
    }

    private function handleSetCategoryCallback(
        string $callbackQueryId,
        User $user,
        string $chatId,
        ?int $messageId,
        int $transactionId,
        int $categoryId,
    ): void {
        $transaction = Transaction::query()->with(['account', 'category'])->find($transactionId);

        if (
            ! $transaction instanceof Transaction
            || ! in_array($transaction->type, ['expense', 'income'], true)
            || ! $this->familyAccessService->canEditTransaction($user, $transaction)
        ) {
            $this->telegramClient->answerCallbackQuery(
                $callbackQueryId,
                __('budget.telegram.category_update_unavailable'),
            );

            return;
        }

        $category = Category::query()
            ->whereKey($categoryId)
            ->where('user_id', $transaction->user_id)
            ->where('type', $transaction->type)
            ->first();

        if (! $category instanceof Category) {
            $this->telegramClient->answerCallbackQuery(
                $callbackQueryId,
                __('budget.telegram.category_update_unavailable'),
            );

            return;
        }

        $transaction->forceFill([
            'category_id' => $category->getKey(),
        ])->save();

        $transaction->setRelation('category', $category);

        $this->telegramClient->answerCallbackQuery(
            $callbackQueryId,
            __('budget.telegram.category_updated', ['category' => $category->display_name]),
        );

        $text = $this->formatTransactionCardMessage($transaction);
        $replyMarkup = $this->transactionActionInlineKeyboard($transaction);

        if ($messageId !== null) {
            $this->telegramClient->editMessageText($chatId, $messageId, $text, replyMarkup: $replyMarkup);
        } else {
            $this->telegramClient->sendMessage($chatId, $text, replyMarkup: $replyMarkup);
        }
    }

    private function handleCancelCategoryPickerCallback(
        string $callbackQueryId,
        User $user,
        string $chatId,
        ?int $messageId,
        int $transactionId,
    ): void {
        $transaction = Transaction::query()->with(['account', 'category'])->find($transactionId);
        $this->telegramClient->answerCallbackQuery($callbackQueryId);

        if (
            ! $transaction instanceof Transaction
            || ! $this->familyAccessService->canEditTransaction($user, $transaction)
        ) {
            return;
        }

        $text = $this->formatTransactionCardMessage($transaction);
        $replyMarkup = $this->transactionActionInlineKeyboard($transaction);

        if ($messageId !== null) {
            $this->telegramClient->editMessageText($chatId, $messageId, $text, replyMarkup: $replyMarkup);
        } else {
            $this->telegramClient->sendMessage($chatId, $text, replyMarkup: $replyMarkup);
        }
    }

    private function formatTransactionCardMessage(Transaction $transaction): string
    {
        if ($transaction->external_source === 'monobank') {
            return $this->notificationDispatchService->formatMonobankTransactionMessage($transaction);
        }

        return $this->formatManualTransactionMessage($transaction);
    }

    private function formatManualTransactionMessage(Transaction $transaction, ?string $budgetAlert = null): string
    {
        $transaction->loadMissing(['account', 'category']);
        $account = $transaction->account;
        $currency = $account?->currency ?? 'UAH';
        $sign = $transaction->type === 'income' ? '+' : '-';

        $lines = [
            '✅ <b>'.e(__('budget.telegram.transaction_saved')).'</b>',
            "{$sign}<b>".e(MoneyFormatter::format($transaction->amount, $currency)).'</b>'.($account instanceof Account ? ' · '.e($account->name) : ''),
            e(__('budget.categories.single')).': '.e($transaction->category?->display_name ?? __('budget.categories.without_category')),
        ];

        if (filled($transaction->note)) {
            $lines[] = e(__('budget.common.note')).': '.e((string) $transaction->note);
        }

        if ($account instanceof Account) {
            $lines[] = e(__('budget.common.balance')).': <b>'.e(MoneyFormatter::format($account->balance, $account->currency)).'</b>';
        }

        if ($budgetAlert !== null) {
            $lines[] = '';
            $lines[] = e($budgetAlert);
        }

        return implode("\n", $lines);
    }

    private function resolveCommand(string $text): string
    {
        $normalized = trim($text);
        $firstWord = mb_strtolower(strtok($normalized, ' ') ?: '', 'UTF-8');

        if (str_starts_with($firstWord, '/')) {
            return explode('@', $firstWord)[0];
        }

        $buttonMap = [
            '💰 Баланс' => '/balance',
            '💰 Balance' => '/balance',
            '📊 Бюджети' => '/budgets',
            '📊 Budgets' => '/budgets',
            '🎯 Цілі' => '/goals',
            '🎯 Goals' => '/goals',
            '🧾 Останні' => '/last',
            '🧾 Recent' => '/last',
            '📈 Звіт' => '/report',
            '📈 Report' => '/report',
            '❓ Допомога' => '/help',
            '❓ Help' => '/help',
        ];

        return $buttonMap[$normalized] ?? $firstWord;
    }

    /**
     * @return array{0: ?string, 1: string}
     */
    private function extractFirstAccountTag(string $text): array
    {
        if (! preg_match('/(?:^|\s)@(?:"([^"]+)"|([^\s]+))/u', $text, $matches, PREG_OFFSET_CAPTURE)) {
            return [null, trim($text)];
        }

        $tag = ($matches[1][0] ?? '') !== '' ? $matches[1][0] : ($matches[2][0] ?? '');
        $matchStart = (int) $matches[0][1];
        $matchLength = strlen((string) $matches[0][0]);

        $withoutTag = substr($text, 0, $matchStart).' '.substr($text, $matchStart + $matchLength);
        $cleaned = trim((string) preg_replace('/\s+/u', ' ', $withoutTag));

        return [trim($tag) !== '' ? trim($tag) : null, $cleaned];
    }

    /**
     * @return array{amount: float, from_query: string, to_query: string, note: string}|null
     */
    private function parseTransferCommand(string $text): ?array
    {
        $body = trim((string) preg_replace('/^\/?(?:transfer|переказ)(?:@\S+)?\s+/iu', '', trim($text), 1));

        if (! preg_match('/^(\d+(?:[.,]\d{1,2})?)\s+(.+)$/u', $body, $matches)) {
            return null;
        }

        $amount = round((float) str_replace(',', '.', $matches[1]), 2);

        if ($amount <= 0) {
            return null;
        }

        $rest = trim($matches[2]);
        [$fromQuery, $afterFrom] = $this->extractFirstAccountTag($rest);

        if ($fromQuery === null) {
            return null;
        }

        $afterFrom = trim((string) preg_replace('/^(?:->|→|>|в|на|to)\s+/iu', '', $afterFrom, 1));
        [$toQuery, $note] = $this->extractFirstAccountTag($afterFrom);

        if ($toQuery === null) {
            return null;
        }

        $note = trim((string) preg_replace('/^(?:->|→|>)\s*/u', '', $note));

        return [
            'amount' => $amount,
            'from_query' => $fromQuery,
            'to_query' => $toQuery,
            'note' => $note,
        ];
    }

    /**
     * @return array{amount: float, goal_query: string, account_query: ?string}|null
     */
    private function parseGoalContributionCommand(string $text): ?array
    {
        $body = trim((string) preg_replace('/^\/?(?:goal|ціль)(?:@\S+)?\s+/iu', '', trim($text), 1));

        if (! preg_match('/^\+?\s*(\d+(?:[.,]\d{1,2})?)\s+(.+)$/u', $body, $matches)) {
            return null;
        }

        $amount = round((float) str_replace(',', '.', $matches[1]), 2);

        if ($amount <= 0) {
            return null;
        }

        [$accountQuery, $goalQuery] = $this->extractFirstAccountTag($matches[2]);

        if ($goalQuery === '') {
            return null;
        }

        return [
            'amount' => $amount,
            'goal_query' => $goalQuery,
            'account_query' => $accountQuery,
        ];
    }

    private function findWritableAccountByQuery(User $user, string $query): ?Account
    {
        $needle = mb_strtolower(trim($query), 'UTF-8');

        if ($needle === '') {
            return null;
        }

        $accounts = $this->familyAccessService
            ->writableAccountsQuery($user)
            ->where('accounts.is_archived', false)
            ->orderBy('accounts.id')
            ->get();

        if ($accounts->isEmpty()) {
            return null;
        }

        $exact = $accounts->first(fn (Account $account): bool => mb_strtolower($account->name, 'UTF-8') === $needle);

        if ($exact instanceof Account) {
            return $exact;
        }

        $prefix = $accounts->first(fn (Account $account): bool => str_starts_with(mb_strtolower($account->name, 'UTF-8'), $needle));

        if ($prefix instanceof Account) {
            return $prefix;
        }

        $substring = $accounts->first(fn (Account $account): bool => str_contains(mb_strtolower($account->name, 'UTF-8'), $needle));

        if ($substring instanceof Account) {
            return $substring;
        }

        $currencyMatch = $accounts->first(fn (Account $account): bool => mb_strtolower((string) $account->currency, 'UTF-8') === $needle);

        if ($currencyMatch instanceof Account) {
            return $currencyMatch;
        }

        $typeAlias = match ($needle) {
            'cash', 'готівка', 'кеш' => 'cash',
            'card', 'картка', 'карта' => 'card',
            'bank', 'банк' => 'bank',
            'savings', 'заощадження', 'скарбничка', 'копілка' => 'savings',
            default => null,
        };

        if ($typeAlias !== null) {
            return $accounts->first(fn (Account $account): bool => $account->type === $typeAlias);
        }

        return null;
    }

    private function sendAccountNotFoundMessage(User $user, string $chatId, string $query): void
    {
        $availableNames = $this->familyAccessService
            ->writableAccountsQuery($user)
            ->where('accounts.is_archived', false)
            ->orderBy('accounts.name')
            ->limit(6)
            ->pluck('accounts.name')
            ->implode(', ');

        if ($availableNames === '') {
            $this->telegramClient->sendMessage($chatId, e(__('budget.telegram.no_accounts')), replyMarkup: $this->mainMenuKeyboard());

            return;
        }

        $this->telegramClient->sendMessage(
            $chatId,
            e(__('budget.telegram.account_not_found', [
                'query' => $query,
                'accounts' => $availableNames,
            ])),
            replyMarkup: $this->mainMenuKeyboard(),
        );
    }

    /**
     * @param  Collection<int, SavingsGoal>  $goals
     */
    private function matchGoalByQuery(Collection $goals, string $query): ?SavingsGoal
    {
        $needle = mb_strtolower(trim($query), 'UTF-8');

        if ($needle === '') {
            return null;
        }

        return $goals->first(fn (SavingsGoal $goal): bool => mb_strtolower($goal->name, 'UTF-8') === $needle)
            ?? $goals->first(fn (SavingsGoal $goal): bool => str_starts_with(mb_strtolower($goal->name, 'UTF-8'), $needle))
            ?? $goals->first(fn (SavingsGoal $goal): bool => str_contains(mb_strtolower($goal->name, 'UTF-8'), $needle));
    }

    /**
     * @return array<string, mixed>
     */
    private function mainMenuKeyboard(): array
    {
        return [
            'keyboard' => [
                [
                    ['text' => __('budget.telegram.btn_balance')],
                    ['text' => __('budget.telegram.btn_budgets')],
                    ['text' => __('budget.telegram.btn_goals')],
                ],
                [
                    ['text' => __('budget.telegram.btn_last')],
                    ['text' => __('budget.telegram.btn_report')],
                    ['text' => __('budget.telegram.btn_help')],
                ],
            ],
            'resize_keyboard' => true,
            'is_persistent' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function reportInlineKeyboard(): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => __('budget.telegram.btn_report_today'), 'callback_data' => 'report:today'],
                    ['text' => __('budget.telegram.btn_report_week'), 'callback_data' => 'report:week'],
                    ['text' => __('budget.telegram.btn_report_month'), 'callback_data' => 'report:month'],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function transactionActionInlineKeyboard(Transaction $transaction): array
    {
        $transactionId = (int) $transaction->getKey();
        $buttons = [];

        if ($transaction->external_source !== 'monobank') {
            $buttons[] = [
                'text' => __('budget.telegram.btn_undo_transaction'),
                'callback_data' => "tx:undo:{$transactionId}",
            ];
        }

        if (in_array($transaction->type, ['expense', 'income'], true)) {
            $buttons[] = [
                'text' => __('budget.telegram.btn_change_category'),
                'callback_data' => "tx:cat:{$transactionId}:0",
            ];
        }

        return [
            'inline_keyboard' => $buttons !== [] ? [$buttons] : [],
        ];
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
