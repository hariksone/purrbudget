<?php

namespace App\Mcp\Prompts;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('categorize_uncategorized')]
#[Title('Categorize Uncategorized Transactions')]
#[Description('Guides the AI assistant to inspect uncategorized or "Other" transactions, propose category updates, and suggest reusable auto-categorization rules.')]
class CategorizeUncategorizedPrompt extends Prompt
{
    use AuthorizesMcpRequests;

    /**
     * @return array<int, Response>
     */
    public function handle(Request $request): array
    {
        $user = $this->resolveUser($request);
        $locale = $user?->preferredLocale() ?? 'uk';
        $period = is_string($request->get('period')) && trim((string) $request->get('period')) !== ''
            ? trim((string) $request->get('period'))
            : 'last_30_days';

        $languageHint = $locale === 'uk' ? 'Ukrainian' : 'English';

        $systemMessage = <<<TEXT
You are a meticulous bookkeeping assistant connected to PurrBudget MCP.
Reply in {$languageHint}. Always confirm proposed category changes and new rules with the user before calling write tools (`update_transaction`, `create_category_rule`) unless the user explicitly asks to apply them immediately.
TEXT;

        $userMessage = <<<TEXT
Review my recent uncategorized and "Other" transactions for period `{$period}`.

Steps to follow:
1. Call `list_categories_and_rules` to get my exact category IDs and existing rules.
2. Call `list_transactions` with `period: "{$period}"`, `uncategorized: true`, `limit: 50`.
3. Also inspect transactions categorized under `expense_other` or `income_other` if relevant.
4. Group similar merchants/descriptions together and present a clean table with:
   - Transaction IDs, merchant/note, amount, MCC (if present)
   - Recommended category (name + ID)
   - Suggested reusable `create_category_rule` pattern (`match_text` and/or `mcc`)
5. Ask for my confirmation before applying edits.
TEXT;

        return [
            Response::text($systemMessage)->asAssistant(),
            Response::text($userMessage),
        ];
    }

    /**
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument(
                name: 'period',
                description: 'Period preset to review: this_month, last_month, last_7_days, last_30_days, or this_year.',
                required: false,
            ),
        ];
    }
}
