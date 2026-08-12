<?php

namespace App\Services\Exports;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TransactionCsvExportService
{
    public function download(User $user): StreamedResponse
    {
        return response()->streamDownload(function () use ($user): void {
            $stream = fopen('php://output', 'wb');

            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, [
                __('budget.exports.date'),
                __('budget.exports.time'),
                __('budget.exports.type'),
                __('budget.exports.amount'),
                __('budget.exports.currency'),
                __('budget.exports.account'),
                __('budget.exports.destination_account'),
                __('budget.exports.category'),
                __('budget.exports.note'),
            ], ';');

            foreach ($this->transactionsQuery($user)->lazyById(200) as $transaction) {
                fputcsv($stream, [
                    $transaction->happened_at->toDateString(),
                    $transaction->happened_at->format('H:i'),
                    __('budget.transaction_types.'.$transaction->type),
                    number_format((float) $transaction->amount, 2, '.', ''),
                    $transaction->account?->currency ?? 'UAH',
                    $this->sanitizeCsvCell($transaction->account?->name),
                    $this->sanitizeCsvCell($transaction->transferDestinationAccount?->name),
                    $this->sanitizeCsvCell($transaction->category?->display_name),
                    $this->sanitizeCsvCell($transaction->note),
                ], ';');
            }

            fclose($stream);
        }, 'purrbudget-transactions-'.now()->format('Y-m-d_H-i-s').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return Builder<Transaction>
     */
    private function transactionsQuery(User $user): Builder
    {
        return Transaction::query()
            ->whereBelongsTo($user)
            ->with([
                'account:id,name,currency',
                'category:id,name,system_key',
                'transferDestinationAccount:id,name',
            ])
            ->orderBy('id');
    }

    private function sanitizeCsvCell(?string $value): ?string
    {
        if (filled($value) && in_array($value[0], ['=', '+', '-', '@'], true)) {
            return "'{$value}";
        }

        return $value;
    }
}
