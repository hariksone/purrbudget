<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Monobank\MonobankSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MonobankWebhookController extends Controller
{
    public function handle(Request $request, string $token, MonobankSyncService $monobankSyncService): JsonResponse
    {
        $user = User::query()
            ->where('monobank_webhook_token', $token)
            ->first();

        if (! $user instanceof User) {
            abort(404);
        }

        if ($request->isMethod('GET')) {
            return response()->json(['status' => 'ok']);
        }

        $monobankSyncService->handleWebhook($user, $request->all());

        return response()->json(['status' => 'ok']);
    }
}
