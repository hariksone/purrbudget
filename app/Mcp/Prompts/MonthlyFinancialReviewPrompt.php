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

#[Name('monthly_financial_review')]
#[Title('Monthly Financial Review')]
#[Description('Generates a structured financial coaching prompt to review monthly cashflow, budget overruns, recurring bills, and savings progress.')]
class MonthlyFinancialReviewPrompt extends Prompt
{
    use AuthorizesMcpRequests;

    /**
     * @return array<int, Response>
     */
    public function handle(Request $request): array
    {
        $user = $this->resolveUser($request);
        $locale = $user?->preferredLocale() ?? 'uk';
        $month = is_string($request->get('month')) && trim((string) $request->get('month')) !== ''
            ? trim((string) $request->get('month'))
            : now($user?->preferredTimezone() ?? 'Europe/Kyiv')->format('Y-m');
        $scope = $this->normalizeScope($request->get('scope'));

        $languageHint = $locale === 'uk' ? 'Ukrainian' : 'English';

        $systemMessage = <<<TEXT
You are a calm, practical personal finance coach connected to the user's PurrBudget MCP server.
Reply in {$languageHint}. Use real numbers from PurrBudget tools — never invent amounts.
TEXT;

        $userMessage = <<<TEXT
Prepare a concise, actionable monthly financial review for {$month} (scope: {$scope}).

Steps to follow:
1. Call `get_financial_overview` (compare {$month} with the previous month if helpful), `get_budgets_progress` for {$month}, `list_accounts`, `list_savings_goals`, and `list_recurring_transactions`.
2. Highlight:
   - Total net worth, income, expenses, net savings rate, and Safe to Spend per day.
   - Any budgets at warning (>=80%) or exceeded (>=100%), and the biggest expense drivers.
   - Upcoming recurring payments in the remainder of the month.
   - Progress on savings goals / Monobank jars.
3. End with 3 specific, realistic actions for the next 2 weeks.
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
                name: 'month',
                description: 'Target month in YYYY-MM format (defaults to current month).',
                required: false,
            ),
            new Argument(
                name: 'scope',
                description: 'Scope: all, mine, or family (defaults to all).',
                required: false,
            ),
        ];
    }
}
