<?php

namespace App\Http\Controllers;

use App\Models\FamilyInvitation;
use App\Models\User;
use App\Services\Family\FamilyAccessService;
use App\Services\Family\FamilyService;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

class FamilyInvitationController extends Controller
{
    public function show(
        Request $request,
        string $token,
        FamilyAccessService $familyAccessService,
    ): View {
        $invitation = FamilyInvitation::query()
            ->where('token', $token)
            ->with(['family', 'inviter'])
            ->first();

        $user = $request->user();

        if (! $user instanceof User) {
            $request->session()->put('url.intended', route('family.invitations.show', ['token' => $token]));
        }

        $alreadyInFamily = $user instanceof User && $familyAccessService->familyIdFor($user) !== null;

        return view('family.invite', [
            'invitation' => $invitation,
            'isValid' => $invitation instanceof FamilyInvitation && $invitation->isPending(),
            'user' => $user,
            'alreadyInFamily' => $alreadyInFamily,
        ]);
    }

    public function accept(
        Request $request,
        string $token,
        FamilyService $familyService,
    ): RedirectResponse {
        $user = $request->user();

        if (! $user instanceof User) {
            $request->session()->put('url.intended', route('family.invitations.show', ['token' => $token]));

            return redirect('/login');
        }

        $invitation = FamilyInvitation::query()
            ->where('token', $token)
            ->with('family')
            ->first();

        if (! $invitation instanceof FamilyInvitation || ! $invitation->isPending()) {
            Notification::make()
                ->title(__('budget.family.invite_invalid'))
                ->danger()
                ->send();

            return redirect('/family');
        }

        try {
            $familyService->acceptInvitation($invitation, $user);

            Notification::make()
                ->title(__('budget.family.joined_success', ['family' => $invitation->family?->name]))
                ->success()
                ->send();
        } catch (Throwable $exception) {
            Notification::make()
                ->title($exception->getMessage())
                ->danger()
                ->send();
        }

        return redirect('/family');
    }
}
