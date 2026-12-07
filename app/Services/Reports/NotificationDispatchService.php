<?php

namespace App\Services\Reports;

use App\Mail\BudgetSummaryReportMail;
use App\Models\Account;
use App\Models\FamilyMember;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budgets\BudgetProgressService;
use App\Services\Family\FamilyAccessService;
use App\Services\Telegram\TelegramClient;
use App\Support\MoneyFormatter;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Traits\Localizable;
use Throwable;

class NotificationDispatchService
{
    use Localizable;

    public function __construct(
        private readonly BudgetReportService $budgetReportService,
        private readonly BudgetProgressService $budgetProgressService,
        private readonly FamilyAccessService $familyAccessService,
        private readonly TelegramClient $telegramClient,
    ) {}

    /**
     * @return array{email: bool, telegram: bool}
     */
    public function sendReportToUser(
        User $user,
        ?Carbon $from = null,
        ?Carbon $to = null,
        bool $force = false,
        ?Carbon $sentAt = null,
        string $sentAtColumn = 'last_report_sent_at',
    ): array {
        return $this->withLocale($user->preferredLocale(), function () use ($user, $from, $to, $force, $sentAt, $sentAtColumn): array {
            [$periodFrom, $periodTo] = $this->resolveReportPeriod($user, $from, $to);
            $summary = $this->budgetReportService->buildSummary($user, $periodFrom, $periodTo);

            $emailSent = false;
            $telegramSent = false;

            if (($force || $user->email_reports_enabled) && $user->hasDeliverableEmail()) {
                Mail::to($user)->send(new BudgetSummaryReportMail($user, $summary));
                $emailSent = true;
            }

            if (($force || $user->telegram_reports_enabled) && $user->hasTelegramLinked() && $this->telegramClient->isConfigured()) {
                $message = $this->budgetReportService->formatTelegramMessage($summary);
                $telegramSent = $this->telegramClient->sendMessage(
                    (string) $user->telegram_chat_id,
                    $message,
                    replyMarkup: [
                        'inline_keyboard' => [
                            [
                                ['text' => __('budget.telegram.btn_report_today'), 'callback_data' => 'report:today'],
                                ['text' => __('budget.telegram.btn_report_week'), 'callback_data' => 'report:week'],
                                ['text' => __('budget.telegram.btn_report_month'), 'callback_data' => 'report:month'],
                            ],
                        ],
                    ],
                );
            }

            if (
                ! $force
                && ($emailSent || $telegramSent)
                && in_array($sentAtColumn, ['last_report_sent_at', 'last_daily_report_sent_at'], true)
            ) {
                $user->forceFill([$sentAtColumn => ($sentAt ?? now())->copy()->utc()])->saveQuietly();
            }

            return [
                'email' => $emailSent,
                'telegram' => $telegramSent,
            ];
        });
    }

    public function dispatchScheduledReports(?Carbon $now = null): int
    {
        $reference = ($now ?? now())->copy();
        $sentReportsCount = 0;

        User::query()
            ->where(function (Builder $query): void {
                $query->where('email_reports_enabled', true)
                    ->orWhere('telegram_reports_enabled', true);
            })
            ->lazyById(100)
            ->each(function (User $user) use ($reference, &$sentReportsCount): void {
                if ($this->isPeriodicReportDue($user, $reference)) {
                    try {
                        [$from, $to] = $this->resolvePeriodicReportPeriod($user, $reference);
                        $result = $this->sendReportToUser(
                            $user,
                            $from,
                            $to,
                            sentAt: $reference,
                            sentAtColumn: 'last_report_sent_at',
                        );

                        if ($result['email'] || $result['telegram']) {
                            $sentReportsCount++;
                        }
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }

                if ($this->isDailyReportDue($user, $reference)) {
                    try {
                        [$from, $to] = $this->resolveDailyReportPeriod($user, $reference);
                        $result = $this->sendReportToUser(
                            $user,
                            $from,
                            $to,
                            sentAt: $reference,
                            sentAtColumn: 'last_daily_report_sent_at',
                        );

                        if ($result['email'] || $result['telegram']) {
                            $sentReportsCount++;
                        }
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }
            });

        return $sentReportsCount;
    }

    public function notifyMonobankSyncFailure(Account $account, ?string $errorMessage = null): void
    {
        $user = $account->user;

        if (! $user instanceof User || ! $user->notify_monobank_failures || ! $user->hasTelegramLinked() || ! $this->telegramClient->isConfigured()) {
            return;
        }

        $throttleKey = "monobank:failure-alert:{$account->getKey()}";

        if (! Cache::add($throttleKey, true, now()->addHours(6))) {
            return;
        }

        $this->withLocale($user->preferredLocale(), function () use ($account, $user, $errorMessage): void {
            $lines = [
                '⚠️ <b>'.e(__('budget.reports.monobank_failure_title')).'</b>',
                e(__('budget.reports.monobank_failure_body', ['account' => $account->name])),
            ];

            if (filled($errorMessage)) {
                $lines[] = '<code>'.e(str($errorMessage)->limit(160)->toString()).'</code>';
            }

            $this->telegramClient->sendMessage((string) $user->telegram_chat_id, implode("\n", $lines));
        });
    }

    public function budgetAlertForTransaction(
        Transaction $transaction,
        ?User $recipient = null,
        bool $onlyFamilyBudgets = false,
    ): ?string {
        if ($transaction->type !== 'expense' || $transaction->category_id === null || $transaction->exclude_from_analytics) {
            return null;
        }

        $transaction->loadMissing(['user', 'account', 'category']);
        $user = $recipient ?? $transaction->user;

        if (! $user instanceof User || ! $user->notify_budget_alerts) {
            return null;
        }

        return $this->withLocale($user->preferredLocale(), function () use ($transaction, $user, $onlyFamilyBudgets): ?string {
            $timezone = $user->preferredTimezone();
            $monthStart = $transaction->happened_at->copy()->timezone($timezone)->startOfMonth()->utc();
            $monthEnd = $transaction->happened_at->copy()->timezone($timezone)->endOfMonth()->utc();
            $transactionCurrency = strtoupper((string) ($transaction->account?->currency ?? 'UAH'));
            $transactionCategoryId = (int) $transaction->category_id;

            $matchingItem = $this->budgetProgressService
                ->progressForUser($user, $monthStart, $monthEnd)
                ->first(function (array $item) use ($transactionCategoryId, $transactionCurrency, $onlyFamilyBudgets): bool {
                    if ($onlyFamilyBudgets && $item['budget']->family_id === null) {
                        return false;
                    }

                    if (strtoupper((string) $item['budget']->currency) !== $transactionCurrency) {
                        return false;
                    }

                    if ((int) $item['budget']->category_id === $transactionCategoryId) {
                        return true;
                    }

                    $matchingCategoryIds = $this->familyAccessService->matchingCategoryIds(
                        (int) $item['budget']->user_id,
                        (int) $item['budget']->category_id,
                    );

                    return in_array($transactionCategoryId, $matchingCategoryIds, true);
                });

            if ($matchingItem === null || ! in_array($matchingItem['status'], ['warning', 'exceeded'], true)) {
                return null;
            }

            $categoryName = $matchingItem['budget']->category?->display_name ?? __('budget.categories.without_category');
            $spent = MoneyFormatter::format($matchingItem['spent'], $matchingItem['budget']->currency);
            $limit = MoneyFormatter::format($matchingItem['limit'], $matchingItem['budget']->currency);
            $percent = number_format((float) $matchingItem['percentage'], 0);

            return $matchingItem['status'] === 'exceeded'
                ? '🔴 '.__('budget.telegram.budget_exceeded_alert', [
                    'category' => $categoryName,
                    'spent' => $spent,
                    'limit' => $limit,
                    'percent' => $percent,
                ])
                : '🟡 '.__('budget.telegram.budget_warning_alert', [
                    'category' => $categoryName,
                    'spent' => $spent,
                    'limit' => $limit,
                    'percent' => $percent,
                ]);
        });
    }

    public function notifyBudgetAlertForTransaction(Transaction $transaction, ?int $skipUserId = null): void
    {
        if (! $this->telegramClient->isConfigured()) {
            return;
        }

        $transaction->loadMissing(['user', 'account', 'category']);

        /** @var array<int, array{user: User, only_family: bool}> $recipients */
        $recipients = [];

        if ($transaction->user instanceof User) {
            $recipients[(int) $transaction->user->getKey()] = [
                'user' => $transaction->user,
                'only_family' => false,
            ];
        }

        $accountFamilyId = $transaction->account?->family_id;

        if ($accountFamilyId !== null) {
            FamilyMember::query()
                ->where('family_id', $accountFamilyId)
                ->with('user')
                ->get()
                ->each(function (FamilyMember $member) use (&$recipients): void {
                    if (! $member->user instanceof User) {
                        return;
                    }

                    $memberId = (int) $member->user->getKey();

                    if (! isset($recipients[$memberId])) {
                        $recipients[$memberId] = [
                            'user' => $member->user,
                            'only_family' => true,
                        ];
                    }
                });
        }

        foreach ($recipients as $recipientId => $entry) {
            if ($skipUserId !== null && $recipientId === $skipUserId) {
                continue;
            }

            $recipient = $entry['user'];

            if (! $recipient->hasTelegramLinked()) {
                continue;
            }

            $alert = $this->budgetAlertForTransaction($transaction, $recipient, $entry['only_family']);

            if ($alert === null) {
                continue;
            }

            $dedupeKey = "monobank:budget-alert:tx:{$transaction->getKey()}:u:{$recipientId}";

            if (! Cache::add($dedupeKey, true, now()->addDay())) {
                continue;
            }

            $this->telegramClient->sendMessage((string) $recipient->telegram_chat_id, e($alert));
        }
    }

    public function notifyMonobankTransaction(Transaction $transaction): void
    {
        if (
            ! in_array($transaction->type, ['expense', 'income'], true)
            || $transaction->exclude_from_analytics
            || ! $this->telegramClient->isConfigured()
        ) {
            return;
        }

        $transaction->loadMissing(['user', 'account.user', 'category']);

        /** @var array<int, User> $recipients */
        $recipients = [];

        if ($transaction->user instanceof User) {
            $recipients[(int) $transaction->user->getKey()] = $transaction->user;
        }

        $accountFamilyId = $transaction->account?->family_id;

        if ($accountFamilyId !== null) {
            FamilyMember::query()
                ->where('family_id', $accountFamilyId)
                ->with('user')
                ->get()
                ->each(function (FamilyMember $member) use (&$recipients): void {
                    if ($member->user instanceof User) {
                        $recipients[(int) $member->user->getKey()] = $member->user;
                    }
                });
        }

        foreach ($recipients as $recipientId => $recipient) {
            if (! $recipient->notify_monobank_transactions || ! $recipient->hasTelegramLinked()) {
                continue;
            }

            $dedupeKey = "monobank:tx-push:{$transaction->getKey()}:u:{$recipientId}";

            if (! Cache::add($dedupeKey, true, now()->addDay())) {
                continue;
            }

            $canEdit = $this->familyAccessService->canEditTransaction($recipient, $transaction);
            $showOwnerName = (int) $transaction->user_id !== $recipientId;

            $this->withLocale($recipient->preferredLocale(), function () use ($transaction, $recipient, $canEdit, $showOwnerName): void {
                $replyMarkup = $canEdit
                    ? [
                        'inline_keyboard' => [
                            [
                                [
                                    'text' => __('budget.telegram.btn_change_category'),
                                    'callback_data' => "tx:cat:{$transaction->getKey()}:0",
                                ],
                            ],
                        ],
                    ]
                    : null;

                $this->telegramClient->sendMessage(
                    (string) $recipient->telegram_chat_id,
                    $this->formatMonobankTransactionMessage($transaction, $showOwnerName),
                    replyMarkup: $replyMarkup,
                );
            });
        }
    }

    public function formatMonobankTransactionMessage(Transaction $transaction, bool $includeOwnerName = false): string
    {
        $transaction->loadMissing(['account.user', 'category']);
        $account = $transaction->account;
        $currency = $account?->currency ?? 'UAH';
        $isIncome = $transaction->type === 'income';
        $icon = $isIncome ? '💰' : '💳';
        $sign = $isIncome ? '+' : '-';

        $headline = "{$icon} <b>{$sign}".e(MoneyFormatter::format($transaction->amount, $currency)).'</b>';

        if (filled($transaction->note)) {
            $headline .= ' · '.e((string) $transaction->note);
        }

        $categoryName = $transaction->category?->display_name ?? __('budget.categories.without_category');
        $metaLine = e(__('budget.categories.single')).': <b>'.e($categoryName).'</b>';

        if ($account instanceof Account) {
            $accountLabel = $account->name;

            if ($includeOwnerName && filled($account->user?->name)) {
                $accountLabel .= " ({$account->user->name})";
            }

            $metaLine .= ' · '.e($accountLabel);
        }

        $lines = [$headline, $metaLine];

        if ($account instanceof Account) {
            $lines[] = e(__('budget.common.balance')).': <b>'.e(MoneyFormatter::format($account->balance, $account->currency)).'</b>';
        }

        return implode("\n", $lines);
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveReportPeriod(User $user, ?Carbon $from, ?Carbon $to): array
    {
        if ($from !== null && $to !== null) {
            return [$from, $to];
        }

        $localNow = now($user->preferredTimezone());

        if ($user->report_frequency === 'none' && $user->daily_report_enabled) {
            return [
                $localNow->copy()->startOfDay(),
                $localNow->copy()->endOfDay(),
            ];
        }

        if ($user->report_frequency === 'monthly') {
            return [
                $localNow->copy()->startOfMonth(),
                $localNow->copy()->endOfDay(),
            ];
        }

        return [
            $localNow->copy()->subDays(6)->startOfDay(),
            $localNow->copy()->endOfDay(),
        ];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolvePeriodicReportPeriod(User $user, Carbon $reference): array
    {
        $localNow = $reference->copy()->timezone($user->preferredTimezone());

        if ($user->report_frequency === 'monthly') {
            return [
                $localNow->copy()->subMonthNoOverflow()->startOfMonth(),
                $localNow->copy()->subMonthNoOverflow()->endOfMonth(),
            ];
        }

        return [
            $localNow->copy()->subDays(7)->startOfDay(),
            $localNow->copy()->subDay()->endOfDay(),
        ];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveDailyReportPeriod(User $user, Carbon $reference): array
    {
        $localNow = $reference->copy()->timezone($user->preferredTimezone());
        [$sendHour] = $this->parseSendTime($user->preferredDailyReportSendTime());
        $targetDay = $sendHour < 12
            ? $localNow->copy()->subDay()
            : $localNow->copy();

        return [
            $targetDay->copy()->startOfDay(),
            $targetDay->copy()->endOfDay(),
        ];
    }

    private function isPeriodicReportDue(User $user, Carbon $now): bool
    {
        if (! in_array($user->report_frequency, ['weekly', 'monthly'], true)) {
            return false;
        }

        $timezone = $user->preferredTimezone();
        $localNow = $now->copy()->timezone($timezone);
        [$sendHour, $sendMinute] = $this->parseSendTime($user->preferredReportSendTime());
        $scheduledToday = $localNow->copy()->setTime($sendHour, $sendMinute, 0);

        if ($localNow->lt($scheduledToday)) {
            return false;
        }

        $lastSentLocal = $user->last_report_sent_at?->copy()->timezone($timezone);

        if ($user->report_frequency === 'monthly') {
            if ($localNow->day !== 1) {
                return false;
            }

            return $lastSentLocal === null
                || $lastSentLocal->lt($localNow->copy()->startOfMonth());
        }

        if (! $localNow->isMonday()) {
            return false;
        }

        return $lastSentLocal === null
            || $lastSentLocal->lt($localNow->copy()->startOfDay());
    }

    private function isDailyReportDue(User $user, Carbon $now): bool
    {
        if (! $user->daily_report_enabled) {
            return false;
        }

        $timezone = $user->preferredTimezone();
        $localNow = $now->copy()->timezone($timezone);
        [$sendHour, $sendMinute] = $this->parseSendTime($user->preferredDailyReportSendTime());
        $scheduledToday = $localNow->copy()->setTime($sendHour, $sendMinute, 0);

        if ($localNow->lt($scheduledToday)) {
            return false;
        }

        $lastSentLocal = $user->last_daily_report_sent_at?->copy()->timezone($timezone);

        return $lastSentLocal === null
            || $lastSentLocal->lt($localNow->copy()->startOfDay());
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function parseSendTime(string $time): array
    {
        $normalized = User::normalizeReportSendTime($time) ?? User::DEFAULT_REPORT_SEND_TIME;
        [$hour, $minute] = explode(':', $normalized);

        return [(int) $hour, (int) $minute];
    }
}
