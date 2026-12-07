# PurrBudget

PurrBudget is a personal and family finance tracker built with Laravel and Filament. It helps you manage multi-currency accounts, transactions, category budgets, recurring payments, and savings goals from a single Light & Dark Mode dashboard — with Monobank card/jar synchronization and a Telegram bot for sign-in, quick logging, interactive buttons, and scheduled reports.

## Features

### Authentication & Account Management
- Email/password registration and sign-in, Passkeys support, and **Telegram bot sign-in** (with native phone number confirmation for new users)
- Telegram-registered users can add a real email address and set an initial password in profile settings without needing a prior password
- Unified Ukrainian and English language preference in profile settings (synced with the topbar switcher) applied across the website, Telegram bot, alerts, and reports
- Per-user **timezone** setting (defaults to `Europe/Kyiv`; timestamps stored in UTC and displayed in each user's local timezone across timelines, forms, filters, sync timestamps, and exports)
- Light and Dark Mode support with responsive mobile layouts and installable **PWA** support (Web App Manifest, iOS/Android icons, standalone mode, and offline fallback)
- Profile settings for preferred base currency, phone number, Telegram connection, and notification preferences
- Permanent self-service account deletion that removes all user data atomically
- Strict per-user data isolation across all resources, widgets, and exports

### Family Shared Access
- Single family per user with `Owner`, `Editor`, and `Viewer` roles and single-use invite links (`/family/invite/{token}`)
- Selective **Share with family** toggle on accounts, monthly budgets, and savings goals while private items stay hidden
- Editors can record and manage transactions on shared accounts (with author attribution in the timeline) and contribute to shared goals, while Monobank tokens stay private to account owners
- Scope filter (`All accessible` / `Mine only` / `Family only`) across the dashboard, widgets, transactions, and CSV exports
- Family-aware Telegram bot and Email/Telegram reports automatically include shared family accounts, budgets, savings goals, and totals for family members

### Accounts, Categories & Transactions
- Multi-currency accounts (`UAH`, `USD`, `EUR`, etc.) with automatic balance recalculation, credit limits, and archive support
- **Quick modal transaction creation** (`+ Add`) from the Dashboard, Transactions page, and mobile FAB — with an `Expense | Income | Transfer` segmented toggle, autofocused numeric keypad amount input, currency suffix, automatic preselection of your last-used account, and type-filtered categories
- Income, expense, and same-currency or **cross-currency transfers** (separate debit and credited amounts)
- Timeline transaction feed with search (notes, accounts, localized categories), filters (type, account, category, uncategorized, date range), and **filtered Excel-compatible CSV export**
- 37 localized default categories plus **custom auto-categorization rules** (keywords, MCC codes, priority order, and retroactive application)

### Budgeting & Planning
- **Monthly category budgets** (recurring monthly limits or month-specific overrides) with dashboard progress bars and 80% / 100% threshold states
- **Recurring payments & subscriptions** (weekly, monthly, yearly) with 1-click recording, an upcoming payments dashboard widget, and optional automatic creation on due dates
- **Savings goals** supporting manual progress with quick top-ups, live balance tracking from a linked account, or synced **Monobank jars**

### Multi-Currency Analytics
- Unified **Net Worth** in your preferred base currency with native currency breakdown
- Period-over-period income and expense comparisons
- 6-month / 12-month **Cashflow trend** chart (income, expenses, and net cashflow)
- **Expenses by category** chart with base-currency conversion or single-currency filter
- Automatic exchange rate synchronization from the public Monobank currency API

### Monobank Integration
- 2-step Monobank card and jar import wizards with encrypted token storage
- **Real-time Monobank webhooks** (`/webhooks/monobank/{token}`) for instant card transactions, jar balance updates, internal transfer pairing, and budget threshold alerts
- Automatic pairing of internal transfers between your own connected Monobank cards
- Re-syncs preserve your edited transaction categories, notes, and custom account names
- Every-5-minute scheduled synchronization with per-token rate-limit protection and Telegram failure alerts

### Telegram Bot & Scheduled Reports
- Quick mobile transaction logging directly in Telegram (e.g. `150 coffee`, `-120.50 groceries`, `+5000 freelance`) with automatic category rule matching, instant budget threshold alerts, and an inline **`↩️ Undo`** button
- Persistent bottom reply keyboard (`💰 Balance`, `📊 Budgets`, `🎯 Goals`, `📈 Report`, `❓ Help`), inline report period switcher (`Today` / `7 days` / `Month`), and localized `/` menu commands (`uk` / `en`)
- Bot commands: `/balance`, `/budgets`, `/goals`, `/report`, `/help` — including shared family accounts, budgets, goals, and summaries when in a family
- Independent **periodic reports** (`Disabled` / `Weekly` / `Monthly`) and **daily reports** via Email and Telegram, each with its own configurable send time in the user's timezone

## Tech Stack

- PHP 8.3+
- Laravel 13
- Filament 5 (`devletes/filament-timeline-view`, `marcelweidum/filament-passkeys`, `prunacatalin/filament-locale-switcher`)
- SQLite by default (any Laravel-supported database driver can be configured)
- Tailwind CSS 4 and Vite 8
- Pest 4 and Laravel Pint

## Getting Started

### Prerequisites

- PHP 8.3 or newer
- Composer
- Node.js and npm

### Installation

```bash
git clone https://github.com/hariksone/purrbudget.git purrbudget
cd purrbudget

composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
npm install
npm run build
```

The default `.env.example` uses SQLite. To use another database, update the `DB_*` variables in `.env` before running migrations.

### Run Locally

Start the full development environment (server, queue worker, logs, and Vite):

```bash
composer run dev
```

Or run Laravel and Vite separately:

```bash
php artisan serve
npm run dev
```

Open the application at your configured `APP_URL`. The Filament panel is served at the root URL (`/`).

To run scheduled tasks locally:

```bash
php artisan schedule:work
```

## Integrations & Automation

### Monobank Synchronization

When adding an account or savings goal, use the Monobank import wizard and provide your personal API token from `https://api.monobank.ua/`. Tokens are stored encrypted and excluded from serialization.

Manual sync and webhook registration commands:

```bash
php artisan monobank:set-webhooks
php artisan monobank:dispatch-syncs
php artisan currency:sync-rates
```

When `APP_URL` is a public HTTPS domain, PurrBudget automatically registers a per-user Monobank webhook whenever a card or jar is imported. Run `php artisan monobank:set-webhooks` once in production to enable real-time webhooks for previously connected tokens.

### Telegram Bot & Sign-In

Add your bot credentials to `.env`:

```env
TELEGRAM_BOT_TOKEN=123456:your-bot-token
TELEGRAM_BOT_USERNAME=your_bot_username
TELEGRAM_WEBHOOK_SECRET=your-random-secret
```

- **Production (public HTTPS URL):** register the webhook and bot menu commands with Telegram:
  ```bash
  php artisan telegram:set-webhook
  ```
- **Local development (`.test`, `.local`, `localhost`):** Telegram sign-in polls automatically on `/login`. To use all bot commands and buttons (`150 coffee`, `/balance`, `/budgets`, `/goals`, `/report`, profile linking) locally without a tunnel, run:
  ```bash
  php artisan telegram:poll
  ```

### Scheduled Background Tasks

All jobs run synchronously by default (`QUEUE_CONNECTION=sync`), so no `queue:work` daemon is required. Configure Laravel's scheduler in production:

```cron
* * * * * cd /path/to/purrbudget && php artisan schedule:run >> /dev/null 2>&1
```

Built-in scheduled commands (`routes/console.php`):

| Command | Schedule | Purpose |
| --- | --- | --- |
| `monobank:dispatch-syncs` | Every 5 minutes | Synchronize connected Monobank accounts (rate-limit safe per token) |
| `currency:sync-rates` | Every 6 hours | Refresh currency exchange rates from Monobank API |
| `recurring:process-due` | Daily at 08:00 | Create due automatic recurring transactions |
| `reports:send-scheduled` | Every minute | Send due daily/weekly/monthly Email & Telegram reports at each user's configured time |

## Testing & Code Style

Run the full Pest test suite:

```bash
php artisan test --compact
```

Run a single test file:

```bash
php artisan test --compact tests/Feature/BudgetResourcesTest.php
```

Format changed PHP files with Laravel Pint:

```bash
vendor/bin/pint --dirty --format agent
```

## License

This project is licensed under the MIT License.
