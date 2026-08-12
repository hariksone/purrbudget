<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Exports\TransactionCsvExportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DataExportController extends Controller
{
    public function transactionsCsv(Request $request, TransactionCsvExportService $transactionCsvExportService): StreamedResponse|RedirectResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return redirect('/login');
        }

        return $transactionCsvExportService->download($user);
    }
}
