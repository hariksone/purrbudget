<?php

namespace App\Http\Controllers;

use App\Services\Telegram\TelegramBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class TelegramWebhookController extends Controller
{
    public function handle(Request $request, TelegramBotService $telegramBotService): JsonResponse
    {
        $configuredSecret = (string) config('services.telegram.webhook_secret');
        $providedSecret = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');

        if ($configuredSecret === '' || ! hash_equals($configuredSecret, $providedSecret)) {
            return response()->json(['ok' => false], 403);
        }

        try {
            $telegramBotService->handleUpdate($request->all());
        } catch (Throwable $exception) {
            report($exception);
        }

        return response()->json(['ok' => true]);
    }
}
