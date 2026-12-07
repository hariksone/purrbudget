<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Transactions\TransactionResource;
use App\Services\Family\FamilyAccessService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard\Actions\FilterAction;
use Filament\Pages\Dashboard\Concerns\HasFiltersAction;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsIconAlias;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\On;

class Dashboard extends Page
{
    use HasFiltersAction, HasFiltersForm;

    #[On('open-quick-transaction')]
    public function openQuickTransaction(): void
    {
        $this->mountAction('createTransaction');
    }

    public function applyPeriodPreset(string $preset): void
    {
        $timezone = FilamentTimezone::get();
        $today = now($timezone);

        [$dateFrom, $dateTo] = match ($preset) {
            'last_7_days' => [$today->copy()->subDays(6)->toDateString(), $today->toDateString()],
            'last_30_days' => [$today->copy()->subDays(29)->toDateString(), $today->toDateString()],
            'last_month' => [
                $today->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(),
                $today->copy()->subMonthNoOverflow()->endOfMonth()->toDateString(),
            ],
            'this_year' => [$today->copy()->startOfYear()->toDateString(), $today->toDateString()],
            default => [null, null],
        };

        $this->filters = [
            ...($this->filters ?? []),
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
        ];
    }

    public function activePeriodPreset(): ?string
    {
        $dateFrom = $this->filters['date_from'] ?? null;
        $dateTo = $this->filters['date_to'] ?? null;

        if (blank($dateFrom) && blank($dateTo)) {
            return 'this_month';
        }

        $timezone = FilamentTimezone::get();
        $today = now($timezone);

        $presets = [
            'this_month' => [$today->copy()->startOfMonth()->toDateString(), $today->toDateString()],
            'last_7_days' => [$today->copy()->subDays(6)->toDateString(), $today->toDateString()],
            'last_30_days' => [$today->copy()->subDays(29)->toDateString(), $today->toDateString()],
            'last_month' => [
                $today->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(),
                $today->copy()->subMonthNoOverflow()->endOfMonth()->toDateString(),
            ],
            'this_year' => [$today->copy()->startOfYear()->toDateString(), $today->toDateString()],
        ];

        foreach ($presets as $key => [$expectedFrom, $expectedTo]) {
            if ($dateFrom === $expectedFrom && $dateTo === $expectedTo) {
                return $key;
            }
        }

        return null;
    }

    protected static string $routePath = '/';

    protected static ?int $navigationSort = -2;

    public static function getNavigationLabel(): string
    {
        return __('budget.logo.budget');
    }

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return static::$navigationIcon
            ?? FilamentIcon::resolve(PanelsIconAlias::PAGES_DASHBOARD_NAVIGATION_ITEM)
            ?? (Filament::hasTopNavigation() ? Heroicon::Home : Heroicon::OutlinedHome);
    }

    public static function getRoutePath(Panel $panel): string
    {
        return static::$routePath;
    }

    public function persistsFiltersInSession(): bool
    {
        return false;
    }

    /**
     * @return array<class-string<Widget> | WidgetConfiguration>
     */
    public function getWidgets(): array
    {
        return Filament::getWidgets();
    }

    /**
     * @deprecated Use `getWidgetsSchemaComponents($this->getWidgets())` to transform widgets into schema components instead, which also filters their visibility.
     *
     * @return array<class-string<Widget> | WidgetConfiguration>
     */
    public function getVisibleWidgets(): array
    {
        return $this->filterVisibleWidgets($this->getWidgets());
    }

    /**
     * @return int | array<string, ?int>
     */
    public function getColumns(): int|array
    {
        return 2;
    }

    public function getTitle(): string|Htmlable
    {
        return __('budget.logo.budget');
    }

    protected function getHeaderActions(): array
    {
        return [
            TransactionResource::makeQuickCreateAction(fn () => $this->redirect(static::getUrl(), navigate: true)),
            FilterAction::make()
                ->schema([
                    Select::make('scope')
                        ->label(__('budget.family.scope_label'))
                        ->options([
                            'all' => __('budget.family.scopes.all'),
                            'mine' => __('budget.family.scopes.mine'),
                            'family' => __('budget.family.scopes.family'),
                        ])
                        ->default('all')
                        ->visible(fn (): bool => app(FamilyAccessService::class)->familyIdFor(auth()->id()) !== null),
                    DatePicker::make('date_from')
                        ->label(__('budget.dashboard.date_from')),
                    DatePicker::make('date_to')
                        ->label(__('budget.dashboard.date_to')),
                    Select::make('account_id')
                        ->label(__('budget.dashboard.account_filter'))
                        ->options(fn (): array => app(FamilyAccessService::class)
                            ->accessibleAccountsQuery(auth()->id())
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->searchable()
                        ->preload(),
                    Select::make('category_id')
                        ->label(__('budget.dashboard.category_filter'))
                        ->options(fn (): array => app(FamilyAccessService::class)->filterCategoryOptions(auth()->id()))
                        ->searchable()
                        ->preload(),
                ]),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                View::make('filament.pages.dashboard-period-bar')
                    ->viewData(fn (): array => [
                        'activePreset' => $this->activePeriodPreset(),
                    ]),
                ...(method_exists($this, 'getFiltersForm') ? [$this->getFiltersFormContentComponent()] : []),
                $this->getWidgetsContentComponent(),
            ]);
    }

    public function getFiltersFormContentComponent(): Component
    {
        return EmbeddedSchema::make('filtersForm');
    }

    public function getWidgetsContentComponent(): Component
    {
        return Grid::make($this->getColumns())
            ->schema(fn (): array => $this->getWidgetsSchemaComponents($this->getWidgets()));
    }
}
