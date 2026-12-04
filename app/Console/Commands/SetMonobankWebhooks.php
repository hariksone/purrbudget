<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Services\Monobank\MonobankSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('monobank:set-webhooks {url? : Optional public HTTPS base URL, defaults to APP_URL}')]
#[Description('Register real-time Monobank webhooks for all connected Monobank tokens')]
class SetMonobankWebhooks extends Command
{
    public function handle(MonobankSyncService $monobankSyncService): int
    {
        $baseUrl = $this->argument('url');
        $baseUrlString = is_string($baseUrl) && trim($baseUrl) !== '' ? trim($baseUrl) : null;

        $targets = [];

        Account::query()
            ->where('sync_source', 'monobank')
            ->where('is_archived', false)
            ->whereNotNull('user_id')
            ->whereNotNull('sync_token')
            ->with('user')
            ->get()
            ->each(function (Account $account) use (&$targets): void {
                if (! $account->user instanceof User || blank($account->sync_token)) {
                    return;
                }

                $key = $account->user->getKey().':'.hash('sha256', (string) $account->sync_token);
                $targets[$key] = [
                    'user' => $account->user,
                    'token' => (string) $account->sync_token,
                ];
            });

        SavingsGoal::query()
            ->where('external_source', 'monobank_jar')
            ->whereNotNull('user_id')
            ->whereNotNull('sync_token')
            ->with('user')
            ->get()
            ->each(function (SavingsGoal $goal) use (&$targets): void {
                if (! $goal->user instanceof User || blank($goal->sync_token)) {
                    return;
                }

                $key = $goal->user->getKey().':'.hash('sha256', (string) $goal->sync_token);
                $targets[$key] = [
                    'user' => $goal->user,
                    'token' => (string) $goal->sync_token,
                ];
            });

        if ($targets === []) {
            $this->info('No connected Monobank tokens found.');

            return self::SUCCESS;
        }

        $registeredCount = 0;
        $failedCount = 0;

        foreach ($targets as $target) {
            /** @var User $user */
            $user = $target['user'];
            $token = $target['token'];

            try {
                $registeredUrl = $monobankSyncService->registerWebhookForUser($user, $token, $baseUrlString);

                if ($registeredUrl === null) {
                    $this->error('A public HTTPS URL is required to register Monobank webhooks.');

                    return self::FAILURE;
                }

                $registeredCount++;
            } catch (Throwable $exception) {
                $this->error("Failed to register webhook for user #{$user->getKey()}: {$exception->getMessage()}");
                $failedCount++;
            }
        }

        $this->info("Registered {$registeredCount} Monobank webhook(s).".($failedCount > 0 ? " Failed: {$failedCount}." : ''));

        return $failedCount > 0 ? self::FAILURE : self::SUCCESS;
    }
}
