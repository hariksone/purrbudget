<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('accounts')) {
            return;
        }

        DB::table('accounts')
            ->select(['id', 'sync_source', 'sync_meta'])
            ->where('sync_source', 'monobank')
            ->orderBy('id')
            ->get()
            ->each(function (object $account): void {
                $syncMeta = json_decode($account->sync_meta ?? 'null', true);

                $apiBalance = round(((int) data_get($syncMeta, 'balance', 0)) / 100, 2);
                $creditLimit = round(((int) data_get($syncMeta, 'creditLimit', 0)) / 100, 2);

                DB::table('accounts')
                    ->where('id', $account->id)
                    ->update([
                        'opening_balance' => 0,
                        'credit_limit' => $creditLimit,
                        'balance' => round($apiBalance - $creditLimit, 2),
                    ]);
            });
    }

    public function down(): void
    {
        //
    }
};
