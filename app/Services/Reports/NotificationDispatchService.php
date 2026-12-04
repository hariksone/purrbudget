<?php

namespace App\Services\Reports;

use App\Mail\BudgetSummaryReportMail;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budgets\BudgetProgressService;
use App\Services\Telegram\TelegramClient;
use App\Support\MoneyFormatter;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Traits\Localizable;

class NotificationDispatchService
{
    use Localizable;

    public function __construct(
        private readonly BudgetReportService $budgetReportService,
        private readonly BudgetProgressService $budgetProgressService,
        private readonly TelegramClient $telegramClient,
    ) {}

    /**
     * @return array{email: bool, telegram: bool}
     */
    public function sendReportToUser(User $user, ?Carbon $from = null, ?Carbon $to = null, bool $force = false): array
    {
        return $this->withLocale($user->preferredLocale(), function () use ($user, $from, $to, $force): array {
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
                $telegramSent = $this->telegramClient->sendMessage((string) $user->telegram_chat_id, $message);
            }

            if ($emailSent || $telegramSent) {
                $user->forceFill(['last_report_sent_at' => now()])->saveQuietly();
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
        $sentUsersCount = 0;

        User::query()
            ->where(function (Builder $query): void {
                $query->where('email_reports_enabled', true)
                    ->orWhere('telegram_reports_enabled', true);
            })
            ->lazyById(100)
            ->each(function (User $user) use ($reference, &$sentUsersCount): void {
                if (! $this->isReportDue($user, $reference)) {
                    return;
                }

                [$from, $to] = $user->report_frequency === 'monthly'
                    ? [
                        $reference->copy()->subMonthNoOverflow()->startOfMonth(),
                        $reference->copy()->subMonthNoOverflow()->endOfMonth(),
                    ]
                    : [
                        $reference->copy()->subDays(7)->startOfDay(),
                        $reference->copy()->subDay()->endOfDay(),
                    ];

                $result = $this->sendReportToUser($user, $from, $to);

                if ($result['email'] || $result['telegram']) {
                    $sentUsersCount++;
                }
            });

        return $sentUsersCount;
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

    public function budgetAlertForTransaction(Transaction $transaction): ?string
    {
        if ($transaction->type !== 'expense' || $transaction->category_id === null) {
            return null;
        }

        $user = $transaction->user;

        if (! $user instanceof User || ! $user->notify_budget_alerts) {
            return null;
        }

        return $this->withLocale($user->preferredLocale(), function () use ($transaction, $user): ?string {
            $monthStart = $transaction->happened_at->copy()->startOfMonth();
            $monthEnd = $transaction->happened_at->copy()->endOfMonth();

            $matchingItem = $this->budgetProgressService
                ->progressForUser($user, $monthStart, $monthEnd, null, (int) $transaction->category_id)
                ->first(fn (array $item): bool => strtoupper((string) $item['budget']->currency) === strtoupper((string) ($transaction->account?->currency ?? 'UAH')));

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

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveReportPeriod(User $user, ?Carbon $from, ?Carbon $to): array
    {
        if ($from !== null && $to !== null) {
            return [$from, $to];
        }

        if ($user->report_frequency === 'monthly') {
            return [now()->startOfMonth(), now()->endOfDay()];
        }

        return [now()->subDays(6)->startOfDay(), now()->endOfDay()];
    }

    private function isReportDue(User $user, Carbon $now): bool
    {
        if ($user->report_frequency === 'monthly') {
            if ($now->day !== 1) {
                return false;
            }

            return $user->last_report_sent_at === null
                || $user->last_report_sent_at->lt($now->copy()->startOfMonth());
        }

        if (! $now->isMonday()) {
            return false;
        }

        return $user->last_report_sent_at === null
            || $user->last_report_sent_at->lt($now->copy()->subDays(6));
    }
}
