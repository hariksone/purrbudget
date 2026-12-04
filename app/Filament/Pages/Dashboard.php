<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Category;
use App\Services\Family\FamilyAccessService;
use BackedEnum;
use Filament\Actions\Action;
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
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsIconAlias;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Contracts\Support\Htmlable;

class Dashboard extends Page
{
    use HasFiltersAction, HasFiltersForm;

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
            Action::make('quickExpense')
                ->label(__('budget.transactions.add_expense'))
                ->icon('heroicon-m-minus-circle')
                ->color('danger')
                ->url(fn (): string => TransactionResource::getUrl('create', ['type' => 'expense'])),
            Action::make('quickIncome')
                ->label(__('budget.transactions.add_income'))
                ->icon('heroicon-m-plus-circle')
                ->color('success')
                ->url(fn (): string => TransactionResource::getUrl('create', ['type' => 'income'])),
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
                        ->options(fn (): array => Category::query()
                            ->where('user_id', auth()->id())
                            ->orderBy('name')
                            ->get()
                            ->mapWithKeys(fn (Category $category): array => [$category->getKey() => $category->display_name])
                            ->all())
                        ->searchable()
                        ->preload(),
                ]),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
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
