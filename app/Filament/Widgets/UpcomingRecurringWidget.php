<?php

namespace App\Filament\Widgets;

use App\Models\RecurringTransaction;
use App\Models\User;
use App\Services\Recurring\RecurringTransactionService;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;

class UpcomingRecurringWidget extends Widget
{
    protected static ?int $sort = 7;

    protected string $view = 'filament.widgets.upcoming-recurring-widget';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        $userId = auth()->id();

        if (! $userId) {
            return false;
        }

        $user = auth()->user();
        $timezone = $user instanceof User ? $user->preferredTimezone() : User::DEFAULT_TIMEZONE;

        return RecurringTransaction::query()
            ->where('user_id', $userId)
            ->where('is_active', true)
            ->whereDate('next_run_at', '<=', now($timezone)->addDays(30)->toDateString())
            ->exists();
    }

    public function recordRecurring(int $recurringId): void
    {
        $recurring = RecurringTransaction::query()
            ->whereKey($recurringId)
            ->where('user_id', auth()->id())
            ->where('is_active', true)
            ->first();

        if ($recurring === null) {
            return;
        }

        app(RecurringTransactionService::class)->recordTransaction($recurring);

        Notification::make()
            ->title(__('budget.recurring.recorded_title'))
            ->body(__('budget.recurring.recorded_body', ['name' => $recurring->name]))
            ->success()
            ->send();
    }

    /**
     * @return array{items: Collection<int, RecurringTransaction>}
     */
    protected function getViewData(): array
    {
        $userId = auth()->id();

        if (! $userId) {
            return ['items' => collect()];
        }

        return [
            'items' => app(RecurringTransactionService::class)->upcomingForUser((int) $userId),
        ];
    }
}
