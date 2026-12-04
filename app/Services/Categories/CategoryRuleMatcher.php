<?php

namespace App\Services\Categories;

use App\Models\CategoryRule;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Collection;

class CategoryRuleMatcher
{
    /**
     * @return Collection<int, CategoryRule>
     */
    public function activeRulesForUser(User|int $user): Collection
    {
        $userId = $this->resolveUserId($user);

        return CategoryRule::query()
            ->where('user_id', $userId)
            ->where('is_active', true)
            ->with('category')
            ->orderByDesc('priority')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, CategoryRule>  $rules
     */
    public function match(Collection $rules, string $transactionType, string $text, ?int $mcc = null): ?CategoryRule
    {
        foreach ($rules as $rule) {
            if ($this->matches($rule, $transactionType, $text, $mcc)) {
                return $rule;
            }
        }

        return null;
    }

    public function matches(CategoryRule $rule, string $transactionType, string $text, ?int $mcc = null): bool
    {
        if (filled($rule->transaction_type) && $rule->transaction_type !== $transactionType) {
            return false;
        }

        $hasTextCriterion = filled($rule->match_text);
        $hasMccCriterion = $rule->mcc !== null;

        if (! $hasTextCriterion && ! $hasMccCriterion) {
            return false;
        }

        if ($hasMccCriterion && (int) ($mcc ?? 0) !== (int) $rule->mcc) {
            return false;
        }

        if ($hasTextCriterion) {
            $haystack = mb_strtolower($text, 'UTF-8');
            $phrases = collect(explode(',', (string) $rule->match_text))
                ->map(fn (string $phrase): string => mb_strtolower(trim($phrase), 'UTF-8'))
                ->filter(fn (string $phrase): bool => $phrase !== '')
                ->values();

            if ($phrases->isEmpty()) {
                return false;
            }

            $matchedPhrase = $phrases->contains(
                fn (string $phrase): bool => str_contains($haystack, $phrase),
            );

            if (! $matchedPhrase) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{type: string, text: string, mcc: ?int}
     */
    public function buildTransactionContext(Transaction $transaction): array
    {
        $payload = is_array($transaction->external_payload) ? $transaction->external_payload : [];

        $text = trim(implode(' ', array_filter([
            $transaction->note,
            $payload['description'] ?? null,
            $payload['comment'] ?? null,
            $payload['counterName'] ?? null,
        ])));

        $mcc = isset($payload['mcc']) && is_numeric($payload['mcc'])
            ? (int) $payload['mcc']
            : null;

        return [
            'type' => (string) $transaction->type,
            'text' => $text,
            'mcc' => $mcc,
        ];
    }

    public function applyRulesToExistingTransactions(
        User|int $user,
        ?CategoryRule $singleRule = null,
        bool $onlyUncategorized = false,
    ): int {
        $userId = $this->resolveUserId($user);

        if ($singleRule !== null && (int) $singleRule->user_id !== $userId) {
            return 0;
        }

        $rules = $singleRule !== null
            ? collect([$singleRule])
            : $this->activeRulesForUser($userId);

        if ($rules->isEmpty()) {
            return 0;
        }

        $updatedCount = 0;

        $query = Transaction::query()
            ->where('user_id', $userId)
            ->whereIn('type', ['expense', 'income'])
            ->when(
                $onlyUncategorized,
                fn ($transactionQuery) => $transactionQuery->whereNull('category_id'),
            );

        foreach ($query->lazyById(200) as $transaction) {
            $context = $this->buildTransactionContext($transaction);
            $matchedRule = $this->match($rules, $context['type'], $context['text'], $context['mcc']);

            if ($matchedRule === null || (int) $transaction->category_id === (int) $matchedRule->category_id) {
                continue;
            }

            $transaction->forceFill([
                'category_id' => $matchedRule->category_id,
            ])->saveQuietly();

            $updatedCount++;
        }

        return $updatedCount;
    }

    private function resolveUserId(User|int $user): int
    {
        return $user instanceof User ? (int) $user->getKey() : $user;
    }
}
