<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Telegram\TelegramAuthService;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class TelegramAuthController extends Controller
{
    public function callback(Request $request, TelegramAuthService $telegramAuthService): RedirectResponse
    {
        $payload = $request->query();

        if (! $telegramAuthService->verifyPayload($payload)) {
            Notification::make()
                ->title(__('budget.telegram.auth_failed_title'))
                ->body(__('budget.telegram.auth_failed_body'))
                ->danger()
                ->send();

            return redirect($request->user() instanceof User ? '/profile' : '/login');
        }

        $currentUser = $request->user();

        if ($currentUser instanceof User) {
            $linked = $telegramAuthService->linkToUser($currentUser, $payload);

            Notification::make()
                ->title($linked
                    ? __('budget.telegram.linked_success_title')
                    : __('budget.telegram.already_linked_title'))
                ->body($linked
                    ? __('budget.telegram.linked_success_body')
                    : __('budget.telegram.already_linked_body'))
                ->status($linked ? 'success' : 'danger')
                ->send();

            return redirect('/profile');
        }

        $user = $telegramAuthService->authenticateOrRegister($payload);

        Auth::login($user, remember: true);
        $request->session()->regenerate();

        return redirect('/');
    }
}
