<?php

namespace App\Mcp\Servers;

use App\Mcp\Prompts\CategorizeUncategorizedPrompt;
use App\Mcp\Prompts\MonthlyFinancialReviewPrompt;
use App\Mcp\Resources\CurrentMonthSnapshotResource;
use App\Mcp\Resources\ProfileResource;
use App\Mcp\Tools\ContributeSavingsGoalTool;
use App\Mcp\Tools\CreateCategoryRuleTool;
use App\Mcp\Tools\CreateTransactionTool;
use App\Mcp\Tools\GetBudgetsProgressTool;
use App\Mcp\Tools\GetFinancialOverviewTool;
use App\Mcp\Tools\ListAccountsTool;
use App\Mcp\Tools\ListCategoriesAndRulesTool;
use App\Mcp\Tools\ListRecurringTransactionsTool;
use App\Mcp\Tools\ListSavingsGoalsTool;
use App\Mcp\Tools\ListTransactionsTool;
use App\Mcp\Tools\UpdateTransactionTool;
use App\Mcp\Tools\UpsertBudgetTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('PurrBudget')]
#[Version('1.0.0')]
#[Instructions('Personal and family finance MCP server for PurrBudget. Use read tools to inspect accounts, balances, Safe to Spend, transactions, budgets, savings goals, categories, rules, and recurring payments. Use write tools carefully (only available for Read & Write tokens) to record transactions, update categories/notes/analytics flags, create categorization rules, top up manual savings goals, or manage monthly budgets. Bank-synced Monobank transactions lock amount and timestamp, and Monobank jars are read-only.')]
class PurrBudgetServer extends Server
{
    /**
     * @var array<int, class-string<Server\Tool>>
     */
    protected array $tools = [
        GetFinancialOverviewTool::class,
        ListAccountsTool::class,
        ListTransactionsTool::class,
        GetBudgetsProgressTool::class,
        ListSavingsGoalsTool::class,
        ListCategoriesAndRulesTool::class,
        ListRecurringTransactionsTool::class,
        CreateTransactionTool::class,
        UpdateTransactionTool::class,
        CreateCategoryRuleTool::class,
        ContributeSavingsGoalTool::class,
        UpsertBudgetTool::class,
    ];

    /**
     * @var array<int, class-string<Server\Resource>>
     */
    protected array $resources = [
        ProfileResource::class,
        CurrentMonthSnapshotResource::class,
    ];

    /**
     * @var array<int, class-string<Server\Prompt>>
     */
    protected array $prompts = [
        MonthlyFinancialReviewPrompt::class,
        CategorizeUncategorizedPrompt::class,
    ];
}
