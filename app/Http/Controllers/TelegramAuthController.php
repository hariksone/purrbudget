<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Telegram\TelegramAuthService;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Prunacatalin\FilamentLocaleSwitcher\LocaleResolver;
use Prunacatalin\FilamentLocaleSwitcher\LocaleSwitchPlugin;
use Throwable;

class TelegramAuthController extends Controller
{
    public function start(Request $request, TelegramAuthService $telegramAuthService): JsonResponse
    {
        $resolver = new LocaleResolver(app(LocaleSwitchPlugin::class));
        $locale = User::normalizeLocale((string) $request->session()->get($resolver->sessionKey(), ''))
            ?? User::normalizeLocale(app()->getLocale());

        $challenge = $telegramAuthService->createLoginChallenge($locale);

        if ($challenge === null) {
            return response()->json([
                'message' => __('budget.telegram.not_configured'),
            ], 503);
        }

        $request->session()->put('telegram_login', [
            'token' => $challenge['token'],
            'verifier' => $challenge['verifier'],
        ]);

        return response()->json([
            'url' => $challenge['url'],
            'status' => 'pending',
        ]);
    }

    public function status(
        Request $request,
        TelegramAuthService $telegramAuthService,
        TelegramBotService $telegramBotService,
    ): JsonResponse {
        if ($request->user() instanceof User) {
            return response()->json([
                'status' => 'authenticated',
                'redirect' => url('/'),
            ]);
        }

        $sessionChallenge = $request->session()->get('telegram_login');

        if (
            ! is_array($sessionChallenge)
            || ! is_string($sessionChallenge['token'] ?? null)
            || ! is_string($sessionChallenge['verifier'] ?? null)
        ) {
            return response()->json([
                'status' => 'expired',
            ]);
        }

        $result = $telegramAuthService->checkLoginChallenge(
            $sessionChallenge['token'],
            $sessionChallenge['verifier'],
        );

        if ($result['status'] === 'pending' && $this->shouldAutoPollLocally()) {
            try {
                $telegramBotService->pollUpdates(timeout: 0, autoDeleteWebhookOnConflict: true);

                $result = $telegramAuthService->checkLoginChallenge(
                    $sessionChallenge['token'],
                    $sessionChallenge['verifier'],
                );
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        if ($result['status'] === 'pending') {
            return response()->json([
                'status' => 'pending',
            ]);
        }

        $request->session()->forget('telegram_login');

        if ($result['status'] === 'approved' && $result['user'] instanceof User) {
            Auth::login($result['user'], remember: true);
            $request->session()->regenerate();

            if (filled($result['user']->locale)) {
                $resolver = new LocaleResolver(app(LocaleSwitchPlugin::class));
                $request->session()->put($resolver->sessionKey(), $result['user']->preferredLocale());
            }

            return response()->json([
                'status' => 'authenticated',
                'redirect' => (string) $request->session()->pull('url.intended', url('/')),
            ]);
        }

        return response()->json([
            'status' => 'expired',
        ]);
    }

    private function shouldAutoPollLocally(): bool
    {
        if (! app()->isLocal()) {
            return false;
        }

        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return $host === 'localhost'
            || $host === '127.0.0.1'
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.local');
    }
}
