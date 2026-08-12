# PurrBudget

[Українська версія](README.uk.md)

PurrBudget is a personal budget tracker built with Laravel and Filament. It helps users manage accounts, categories, and transactions from a single dashboard, with optional Monobank account imports and synchronization.

## Screenshots

### Dashboard

![PurrBudget dashboard](docs/screenshots/dashboard.png)

### Transactions

![PurrBudget transactions](docs/screenshots/transactions.png)

## Features

- User registration and sign-in
- Ukrainian and English interfaces
- Personal accounts with balances, currencies, and archive support
- Income, expense, and transfer transactions
- Categorized transactions with localized default categories
- Dashboard summaries for current balance, monthly income, monthly expenses, account balances, and expenses by category
- Dashboard filters for period, account, and category
- Monobank account import and transaction synchronization
- Hourly background synchronization for connected Monobank accounts
- Per-user data isolation

## Tech Stack

- PHP 8.3+
- Laravel 13
- Filament 5
- SQLite by default (other Laravel-supported database drivers can be configured)
- Tailwind CSS 4 and Vite
- Pest 4

## Getting Started

### Prerequisites

Install the following before continuing:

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

The default `.env.example` uses SQLite. To use a different database, update the `DB_*` variables in `.env` before running migrations.

### Run Locally

Start the full development environment:

```bash
composer run dev
```

Or run the application and frontend development server separately:

```bash
php artisan serve
npm run dev
```

Open the application at the URL printed by Laravel. The budget panel is available at the root URL (`/`).

To enable scheduled Monobank synchronization locally, run the scheduler in a separate terminal:

```bash
php artisan schedule:work
```

## Using the Application

1. Register an account or sign in at `/`.
2. Choose Ukrainian or English from the language switcher on the sign-in page.
3. Add an account manually, or import one from Monobank.
4. Add income, expense, or transfer transactions.
5. Review balance and monthly spending widgets on the dashboard.

### Monobank Integration

When creating an account, select the Monobank import flow and provide a personal API token. PurrBudget stores the token encrypted and uses it only to retrieve the selected account and its statements. Imported transactions are matched against the user's default categories when possible.

### Background Synchronization

Connected Monobank accounts are queued for synchronization every hour. Each account has a unique queued job, so overlapping schedule runs do not create duplicate account syncs. Failed jobs retry up to three times with increasing delays.

For production, configure Laravel's scheduler to run every minute and keep a queue worker running:

```cron
* * * * * cd /path/to/purrbudget && php artisan schedule:run >> /dev/null 2>&1
```

```bash
php artisan queue:work
```

You can manually queue all eligible Monobank account synchronizations with:

```bash
php artisan monobank:dispatch-syncs
```

## Testing

Run the complete test suite:

```bash
php artisan test --compact
```

Run a single test file:

```bash
php artisan test --compact tests/Feature/BudgetResourcesTest.php
```

## Code Style

Format changed PHP files with Laravel Pint:

```bash
vendor/bin/pint --dirty --format agent
```

## License

This project is licensed under the MIT License.
