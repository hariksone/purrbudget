<?php

namespace App\Filament\Widgets;

use App\Models\SavingsGoal;
use App\Services\Monobank\MonobankSyncService;
use App\Support\MoneyFormatter;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;
use Throwable;

class SavingsGoalsOverview extends Widget
{
    protected static ?int $sort = 8;

    protected string $view = 'filament.widgets.savings-goals-overview';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        $userId = auth()->id();

        if (! $userId) {
            return false;
        }

        return SavingsGoal::query()
            ->where('user_id', $userId)
            ->where('is_completed', false)
            ->exists();
    }

    public function syncMonobankJar(int $goalId): void
    {
        $goal = SavingsGoal::query()
            ->whereKey($goalId)
            ->where('user_id', auth()->id())
            ->where('external_source', 'monobank_jar')
            ->first();

        if ($goal === null) {
            return;
        }

        try {
            $synced = app(MonobankSyncService::class)->syncJar($goal);

            Notification::make()
                ->title(__('budget.savings_goals.sync_jar_success_title'))
                ->body(__('budget.savings_goals.sync_jar_success_body', [
                    'name' => $synced->name,
                    'amount' => MoneyFormatter::format($synced->current_amount, $synced->currency),
                ]))
                ->success()
                ->send();
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->title(__('budget.savings_goals.sync_jar_error_title'))
                ->body(__('budget.savings_goals.sync_jar_error_body'))
                ->danger()
                ->send();
        }
    }

    /**
     * @return array{goals: Collection<int, SavingsGoal>}
     */
    protected function getViewData(): array
    {
        $userId = auth()->id();

        if (! $userId) {
            return ['goals' => collect()];
        }

        return [
            'goals' => SavingsGoal::query()
                ->where('user_id', $userId)
                ->where('is_completed', false)
                ->with('account')
                ->orderByRaw('CASE WHEN target_date IS NULL THEN 1 ELSE 0 END')
                ->orderBy('target_date')
                ->orderBy('name')
                ->get(),
        ];
    }
}
