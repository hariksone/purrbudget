<?php

namespace App\Services\Categories;

use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\User;
use App\Services\Family\FamilyAccessService;
use Illuminate\Support\Collection;

class UserCategoryService
{
    public function __construct(
        private readonly CategoryRuleMatcher $categoryRuleMatcher,
        private readonly FamilyAccessService $familyAccessService,
    ) {}

    /**
     * @return list<array{system_key: string, name: string, type: string, color: string, icon: string}>
     */
    public function defaultCategories(): array
    {
        return [
            ['system_key' => 'income_salary', 'name' => __('budget.categories.defaults.income_salary', locale: 'uk'), 'type' => 'income', 'color' => '#16A34A', 'icon' => 'heroicon-o-banknotes'],
            ['system_key' => 'income_advance', 'name' => __('budget.categories.defaults.income_advance', locale: 'uk'), 'type' => 'income', 'color' => '#22C55E', 'icon' => 'heroicon-o-wallet'],
            ['system_key' => 'income_freelance', 'name' => __('budget.categories.defaults.income_freelance', locale: 'uk'), 'type' => 'income', 'color' => '#0F766E', 'icon' => 'heroicon-o-briefcase'],
            ['system_key' => 'income_part_time', 'name' => __('budget.categories.defaults.income_part_time', locale: 'uk'), 'type' => 'income', 'color' => '#14B8A6', 'icon' => 'heroicon-o-wrench-screwdriver'],
            ['system_key' => 'income_bonus', 'name' => __('budget.categories.defaults.income_bonus', locale: 'uk'), 'type' => 'income', 'color' => '#84CC16', 'icon' => 'heroicon-o-star'],
            ['system_key' => 'income_cashback', 'name' => __('budget.categories.defaults.income_cashback', locale: 'uk'), 'type' => 'income', 'color' => '#65A30D', 'icon' => 'heroicon-o-arrow-uturn-left'],
            ['system_key' => 'income_refund', 'name' => __('budget.categories.defaults.income_refund', locale: 'uk'), 'type' => 'income', 'color' => '#10B981', 'icon' => 'heroicon-o-arrow-path'],
            ['system_key' => 'income_interest', 'name' => __('budget.categories.defaults.income_interest', locale: 'uk'), 'type' => 'income', 'color' => '#059669', 'icon' => 'heroicon-o-chart-bar'],
            ['system_key' => 'income_sale', 'name' => __('budget.categories.defaults.income_sale', locale: 'uk'), 'type' => 'income', 'color' => '#0891B2', 'icon' => 'heroicon-o-shopping-bag'],
            ['system_key' => 'income_rent', 'name' => __('budget.categories.defaults.income_rent', locale: 'uk'), 'type' => 'income', 'color' => '#0EA5E9', 'icon' => 'heroicon-o-home-modern'],
            ['system_key' => 'income_gift', 'name' => __('budget.categories.defaults.income_gift', locale: 'uk'), 'type' => 'income', 'color' => '#EC4899', 'icon' => 'heroicon-o-gift'],
            ['system_key' => 'income_social', 'name' => __('budget.categories.defaults.income_social', locale: 'uk'), 'type' => 'income', 'color' => '#7C3AED', 'icon' => 'heroicon-o-heart'],
            ['system_key' => 'income_business', 'name' => __('budget.categories.defaults.income_business', locale: 'uk'), 'type' => 'income', 'color' => '#2563EB', 'icon' => 'heroicon-o-building-office-2'],
            ['system_key' => 'income_other', 'name' => __('budget.categories.defaults.income_other', locale: 'uk'), 'type' => 'income', 'color' => '#475569', 'icon' => 'heroicon-o-plus-circle'],
            ['system_key' => 'expense_groceries', 'name' => __('budget.categories.defaults.expense_groceries', locale: 'uk'), 'type' => 'expense', 'color' => '#F59E0B', 'icon' => 'heroicon-o-shopping-cart'],
            ['system_key' => 'expense_cafe', 'name' => __('budget.categories.defaults.expense_cafe', locale: 'uk'), 'type' => 'expense', 'color' => '#F97316', 'icon' => 'heroicon-o-cake'],
            ['system_key' => 'expense_transport', 'name' => __('budget.categories.defaults.expense_transport', locale: 'uk'), 'type' => 'expense', 'color' => '#EAB308', 'icon' => 'heroicon-o-truck'],
            ['system_key' => 'expense_taxi', 'name' => __('budget.categories.defaults.expense_taxi', locale: 'uk'), 'type' => 'expense', 'color' => '#CA8A04', 'icon' => 'heroicon-o-map'],
            ['system_key' => 'expense_auto', 'name' => __('budget.categories.defaults.expense_auto', locale: 'uk'), 'type' => 'expense', 'color' => '#DC2626', 'icon' => 'heroicon-o-wrench'],
            ['system_key' => 'expense_home', 'name' => __('budget.categories.defaults.expense_home', locale: 'uk'), 'type' => 'expense', 'color' => '#F97316', 'icon' => 'heroicon-o-home'],
            ['system_key' => 'expense_utilities', 'name' => __('budget.categories.defaults.expense_utilities', locale: 'uk'), 'type' => 'expense', 'color' => '#FB7185', 'icon' => 'heroicon-o-bolt'],
            ['system_key' => 'expense_internet', 'name' => __('budget.categories.defaults.expense_internet', locale: 'uk'), 'type' => 'expense', 'color' => '#38BDF8', 'icon' => 'heroicon-o-device-phone-mobile'],
            ['system_key' => 'expense_health', 'name' => __('budget.categories.defaults.expense_health', locale: 'uk'), 'type' => 'expense', 'color' => '#EF4444', 'icon' => 'heroicon-o-heart'],
            ['system_key' => 'expense_pharmacy', 'name' => __('budget.categories.defaults.expense_pharmacy', locale: 'uk'), 'type' => 'expense', 'color' => '#F43F5E', 'icon' => 'heroicon-o-beaker'],
            ['system_key' => 'expense_clothes', 'name' => __('budget.categories.defaults.expense_clothes', locale: 'uk'), 'type' => 'expense', 'color' => '#8B5CF6', 'icon' => 'heroicon-o-sparkles'],
            ['system_key' => 'expense_beauty', 'name' => __('budget.categories.defaults.expense_beauty', locale: 'uk'), 'type' => 'expense', 'color' => '#EC4899', 'icon' => 'heroicon-o-face-smile'],
            ['system_key' => 'expense_children', 'name' => __('budget.categories.defaults.expense_children', locale: 'uk'), 'type' => 'expense', 'color' => '#F472B6', 'icon' => 'heroicon-o-academic-cap'],
            ['system_key' => 'expense_pets', 'name' => __('budget.categories.defaults.expense_pets', locale: 'uk'), 'type' => 'expense', 'color' => '#A16207', 'icon' => 'heroicon-o-heart'],
            ['system_key' => 'expense_entertainment', 'name' => __('budget.categories.defaults.expense_entertainment', locale: 'uk'), 'type' => 'expense', 'color' => '#8B5CF6', 'icon' => 'heroicon-o-film'],
            ['system_key' => 'expense_travel', 'name' => __('budget.categories.defaults.expense_travel', locale: 'uk'), 'type' => 'expense', 'color' => '#06B6D4', 'icon' => 'heroicon-o-globe-alt'],
            ['system_key' => 'expense_education', 'name' => __('budget.categories.defaults.expense_education', locale: 'uk'), 'type' => 'expense', 'color' => '#6366F1', 'icon' => 'heroicon-o-book-open'],
            ['system_key' => 'expense_sport', 'name' => __('budget.categories.defaults.expense_sport', locale: 'uk'), 'type' => 'expense', 'color' => '#22C55E', 'icon' => 'heroicon-o-trophy'],
            ['system_key' => 'expense_subscriptions', 'name' => __('budget.categories.defaults.expense_subscriptions', locale: 'uk'), 'type' => 'expense', 'color' => '#64748B', 'icon' => 'heroicon-o-play-circle'],
            ['system_key' => 'expense_gifts', 'name' => __('budget.categories.defaults.expense_gifts', locale: 'uk'), 'type' => 'expense', 'color' => '#FB7185', 'icon' => 'heroicon-o-gift'],
            ['system_key' => 'expense_electronics', 'name' => __('budget.categories.defaults.expense_electronics', locale: 'uk'), 'type' => 'expense', 'color' => '#0EA5E9', 'icon' => 'heroicon-o-computer-desktop'],
            ['system_key' => 'expense_fees', 'name' => __('budget.categories.defaults.expense_fees', locale: 'uk'), 'type' => 'expense', 'color' => '#64748B', 'icon' => 'heroicon-o-receipt-percent'],
            ['system_key' => 'expense_other', 'name' => __('budget.categories.defaults.expense_other', locale: 'uk'), 'type' => 'expense', 'color' => '#475569', 'icon' => 'heroicon-o-minus-circle'],
        ];
    }

    public function ensureDefaultCategories(User|int $user): void
    {
        $userId = $this->resolveUserId($user);
        $existingKeys = Category::query()
            ->where('user_id', $userId)
            ->whereNotNull('system_key')
            ->pluck('system_key')
            ->flip();

        $timestamp = now();
        $missingRows = [];

        foreach ($this->defaultCategories() as $definition) {
            if ($existingKeys->has($definition['system_key'])) {
                continue;
            }

            $missingRows[] = [
                'user_id' => $userId,
                'system_key' => $definition['system_key'],
                'name' => $definition['name'],
                'type' => $definition['type'],
                'color' => $definition['color'],
                'icon' => $definition['icon'],
                'parent_id' => null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
        }

        if ($missingRows !== []) {
            Category::query()->insert($missingRows);
        }
    }

    /**
     * @return Collection<string, Category>
     */
    public function systemCategoriesByKey(User|int $user): Collection
    {
        $userId = $this->resolveUserId($user);

        $this->ensureDefaultCategories($userId);

        return Category::query()
            ->where('user_id', $userId)
            ->whereNotNull('system_key')
            ->get()
            ->keyBy('system_key');
    }

    /**
     * @param  array<string, mixed>  $statementItem
     * @param  Collection<string, Category>|null  $categoriesByKey
     * @param  Collection<int, CategoryRule>|null  $categoryRules
     */
    public function matchMonobankCategory(
        User|int $user,
        array $statementItem,
        ?Collection $categoriesByKey = null,
        ?Collection $categoryRules = null,
    ): ?Category {
        $userId = $this->resolveUserId($user);
        $rules = $categoryRules ?? $this->categoryRuleMatcher->activeRulesForUser($userId);

        if ($rules->isNotEmpty()) {
            $transactionType = ((int) ($statementItem['amount'] ?? 0)) >= 0 ? 'income' : 'expense';
            $text = trim(implode(' ', array_filter([
                $statementItem['description'] ?? null,
                $statementItem['comment'] ?? null,
                $statementItem['counterName'] ?? null,
            ])));
            $mcc = isset($statementItem['mcc']) && is_numeric($statementItem['mcc'])
                ? (int) $statementItem['mcc']
                : null;

            $matchedRule = $this->categoryRuleMatcher->match($rules, $transactionType, $text, $mcc);

            if ($matchedRule?->category instanceof Category) {
                return $this->familyAccessService->resolveEquivalentCategoryForOwner(
                    $userId,
                    $matchedRule->category,
                );
            }
        }

        $systemKey = $this->resolveMonobankCategoryKey($statementItem);

        if ($categoriesByKey !== null) {
            return $categoriesByKey->get($systemKey);
        }

        $this->ensureDefaultCategories($userId);

        return Category::query()
            ->where('user_id', $userId)
            ->where('system_key', $systemKey)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $statementItem
     */
    public function resolveMonobankCategoryKey(array $statementItem): string
    {
        $amount = (int) ($statementItem['amount'] ?? 0);
        $description = mb_strtolower(trim(implode(' ', array_filter([
            $statementItem['description'] ?? null,
            $statementItem['comment'] ?? null,
            $statementItem['counterName'] ?? null,
        ]))));
        $mcc = (int) ($statementItem['mcc'] ?? 0);

        return $amount >= 0
            ? $this->resolveIncomeCategoryKey($description)
            : $this->resolveExpenseCategoryKey($description, $mcc);
    }

    private function resolveIncomeCategoryKey(string $description): string
    {
        return match (true) {
            $this->containsAny($description, ['кешбек', 'cashback']) => 'income_cashback',
            $this->containsAny($description, ['повернен', 'скасуван', 'refund', 'reversal', 'cancel']) => 'income_refund',
            $this->containsAny($description, ['зарплат', 'salary']) => 'income_salary',
            $this->containsAny($description, ['аванс']) => 'income_advance',
            $this->containsAny($description, ['фріланс', 'freelance', 'upwork', 'fiverr']) => 'income_freelance',
            $this->containsAny($description, ['прем', 'bonus']) => 'income_bonus',
            $this->containsAny($description, ['відсот', 'interest']) => 'income_interest',
            $this->containsAny($description, ['olx', 'продаж', 'sale']) => 'income_sale',
            $this->containsAny($description, ['подар']) => 'income_gift',
            default => 'income_other',
        };
    }

    private function resolveExpenseCategoryKey(string $description, int $mcc): string
    {
        return match (true) {
            in_array($mcc, [5411, 5422, 5441, 5451, 5462, 5499], true) || $this->containsAny($description, ['атб', 'сільпо', 'novus', 'metro', 'ashan']) => 'expense_groceries',
            in_array($mcc, [5811, 5812, 5813, 5814], true) => 'expense_cafe',
            in_array($mcc, [4121, 4131, 4784, 4789], true) || $this->containsAny($description, ['uber', 'bolt', 'uklon']) => 'expense_taxi',
            in_array($mcc, [4111], true) => 'expense_transport',
            in_array($mcc, [5511, 5532, 5533, 5541, 5542, 7512, 7523, 7538, 7542], true) => 'expense_auto',
            in_array($mcc, [4814, 4816, 4899], true) || $this->containsAny($description, ['ukraine.com.ua', 'cityhost', 'kyivstar', 'київстар', 'vodafone', 'lifecell', 'triolan', 'volia']) => 'expense_internet',
            in_array($mcc, [4900], true) => 'expense_utilities',
            in_array($mcc, [5200, 5211, 5300, 5310, 5311, 5331, 5712, 5713, 5714], true) || $this->containsAny($description, ['аврора', 'епіцентр', 'jysk', 'ikea', 'ікеа']) => 'expense_home',
            in_array($mcc, [5912], true) || $this->containsAny($description, ['аптека', 'apteka']) => 'expense_pharmacy',
            in_array($mcc, [8011, 8021, 8041, 8042, 8062, 8099], true) => 'expense_health',
            in_array($mcc, [5611, 5621, 5631, 5641, 5651, 5655, 5661, 5691], true) => 'expense_clothes',
            in_array($mcc, [5977, 7230, 7298], true) => 'expense_beauty',
            in_array($mcc, [5995, 742], true) || $this->containsAny($description, ['zoo', 'masterzoo']) => 'expense_pets',
            in_array($mcc, [7832, 7922, 7929, 7991, 7996, 7997], true) => 'expense_entertainment',
            $this->isTravelMcc($mcc) || in_array($mcc, [4511, 4722, 7011], true) => 'expense_travel',
            in_array($mcc, [8211, 8220, 8241, 8244, 8299], true) => 'expense_education',
            in_array($mcc, [5941, 7941, 7998], true) => 'expense_sport',
            in_array($mcc, [5816, 5817, 5818, 7372, 7841], true) || $this->containsAny($description, ['netflix', 'spotify', 'youtube', 'patreon', 'icloud', 'google one', 'google play', 'megogo', 'sweet.tv', 'openai', 'chatgpt', 'claude', 'apple.com/bill']) => 'expense_subscriptions',
            in_array($mcc, [5732, 5734], true) || $this->containsAny($description, ['apple', 'samsung', 'comfy', 'foxtrot', 'allo']) => 'expense_electronics',
            in_array($mcc, [5947], true) => 'expense_gifts',
            $this->containsAny($description, ['коміс', 'fee', 'tax']) => 'expense_fees',
            default => 'expense_other',
        };
    }

    /**
     * @param  list<string>  $needles
     */
    private function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if ($needle !== '' && str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function isTravelMcc(int $mcc): bool
    {
        return $mcc >= 3000 && $mcc <= 3299;
    }

    private function resolveUserId(User|int $user): int
    {
        return $user instanceof User ? (int) $user->getKey() : $user;
    }
}
