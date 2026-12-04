<?php

namespace App\Filament\Pages;

use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\FamilyMember;
use App\Models\User;
use App\Services\Family\FamilyAccessService;
use App\Services\Family\FamilyService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Throwable;
use UnitEnum;

class FamilySettings extends Page
{
    protected static ?string $slug = 'family';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected string $view = 'filament.pages.family-settings';

    public static function getNavigationLabel(): string
    {
        return __('budget.family.title');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('budget.common.settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('budget.family.title');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createFamily')
                ->label(__('budget.family.create_action'))
                ->icon('heroicon-o-plus-circle')
                ->visible(fn (): bool => $this->currentMembership() === null)
                ->schema([
                    TextInput::make('name')
                        ->label(__('budget.family.name'))
                        ->placeholder(__('budget.family.name_placeholder'))
                        ->required()
                        ->maxLength(120),
                ])
                ->action(function (array $data, FamilyService $familyService): void {
                    $user = auth()->user();

                    if (! $user instanceof User) {
                        return;
                    }

                    try {
                        $familyService->createFamily($user, (string) $data['name']);

                        Notification::make()
                            ->title(__('budget.family.created_success'))
                            ->success()
                            ->send();
                    } catch (Throwable $exception) {
                        Notification::make()
                            ->title($exception->getMessage())
                            ->danger()
                            ->send();
                    }
                }),
            Action::make('createInvitation')
                ->label(__('budget.family.create_invite_action'))
                ->icon('heroicon-o-link')
                ->color('primary')
                ->visible(fn (): bool => $this->isOwner())
                ->schema([
                    Select::make('role')
                        ->label(__('budget.family.role'))
                        ->options([
                            'editor' => __('budget.family.roles.editor'),
                            'viewer' => __('budget.family.roles.viewer'),
                        ])
                        ->default('editor')
                        ->in(['editor', 'viewer'])
                        ->required(),
                ])
                ->action(function (array $data, FamilyService $familyService): void {
                    $user = auth()->user();
                    $family = $this->currentFamily();

                    if (! $user instanceof User || ! $family instanceof Family) {
                        return;
                    }

                    $familyService->createInvitation($family, $user, (string) $data['role']);

                    Notification::make()
                        ->title(__('budget.family.invite_created_success'))
                        ->success()
                        ->send();
                }),
            Action::make('renameFamily')
                ->label(__('budget.family.rename_action'))
                ->icon('heroicon-o-pencil-square')
                ->color('gray')
                ->visible(fn (): bool => $this->isOwner())
                ->fillForm(fn (): array => [
                    'name' => $this->currentFamily()?->name ?? '',
                ])
                ->schema([
                    TextInput::make('name')
                        ->label(__('budget.family.name'))
                        ->required()
                        ->maxLength(120),
                ])
                ->action(function (array $data, FamilyService $familyService): void {
                    $user = auth()->user();
                    $family = $this->currentFamily();

                    if (! $user instanceof User || ! $family instanceof Family) {
                        return;
                    }

                    $familyService->renameFamily($family, $user, (string) $data['name']);

                    Notification::make()
                        ->title(__('budget.family.renamed_success'))
                        ->success()
                        ->send();
                }),
            Action::make('leaveFamily')
                ->label(__('budget.family.leave_action'))
                ->icon('heroicon-o-arrow-right-on-rectangle')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription(__('budget.family.leave_description'))
                ->visible(function (): bool {
                    $membership = $this->currentMembership();

                    return $membership !== null && $membership->role !== 'owner';
                })
                ->action(function (FamilyService $familyService): void {
                    $user = auth()->user();

                    if (! $user instanceof User) {
                        return;
                    }

                    $familyService->leaveFamily($user);

                    Notification::make()
                        ->title(__('budget.family.left_success'))
                        ->success()
                        ->send();
                }),
            Action::make('deleteFamily')
                ->label(__('budget.family.delete_action'))
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription(__('budget.family.delete_description'))
                ->visible(fn (): bool => $this->isOwner())
                ->action(function (FamilyService $familyService): void {
                    $user = auth()->user();
                    $family = $this->currentFamily();

                    if (! $user instanceof User || ! $family instanceof Family) {
                        return;
                    }

                    $familyService->deleteFamily($family, $user);

                    Notification::make()
                        ->title(__('budget.family.deleted_success'))
                        ->success()
                        ->send();
                }),
        ];
    }

    public function toggleMemberRole(int $memberId): void
    {
        $user = auth()->user();
        $family = $this->currentFamily();

        if (! $user instanceof User || ! $family instanceof Family || ! $this->isOwner()) {
            return;
        }

        $member = FamilyMember::query()
            ->where('family_id', $family->getKey())
            ->whereKey($memberId)
            ->first();

        if (! $member instanceof FamilyMember || $member->role === 'owner') {
            return;
        }

        $nextRole = $member->role === 'editor' ? 'viewer' : 'editor';
        app(FamilyService::class)->updateMemberRole($family, $user, $member, $nextRole);

        Notification::make()
            ->title(__('budget.family.role_updated_success'))
            ->success()
            ->send();
    }

    public function removeMember(int $memberId): void
    {
        $user = auth()->user();
        $family = $this->currentFamily();

        if (! $user instanceof User || ! $family instanceof Family || ! $this->isOwner()) {
            return;
        }

        $member = FamilyMember::query()
            ->where('family_id', $family->getKey())
            ->whereKey($memberId)
            ->first();

        if (! $member instanceof FamilyMember || $member->role === 'owner') {
            return;
        }

        app(FamilyService::class)->removeMember($family, $user, $member);

        Notification::make()
            ->title(__('budget.family.member_removed_success'))
            ->success()
            ->send();
    }

    public function revokeInvitation(int $invitationId): void
    {
        $user = auth()->user();
        $family = $this->currentFamily();

        if (! $user instanceof User || ! $family instanceof Family || ! $this->isOwner()) {
            return;
        }

        $invitation = FamilyInvitation::query()
            ->where('family_id', $family->getKey())
            ->whereKey($invitationId)
            ->first();

        if (! $invitation instanceof FamilyInvitation) {
            return;
        }

        app(FamilyService::class)->revokeInvitation($family, $user, $invitation);

        Notification::make()
            ->title(__('budget.family.invite_revoked_success'))
            ->success()
            ->send();
    }

    /**
     * @return array{
     *     membership: ?FamilyMember,
     *     family: ?Family,
     *     isOwner: bool,
     *     members: Collection<int, FamilyMember>,
     *     invitations: Collection<int, FamilyInvitation>
     * }
     */
    protected function getViewData(): array
    {
        $membership = $this->currentMembership();
        $family = $membership?->family;
        $isOwner = $membership?->role === 'owner';

        $members = $family instanceof Family
            ? FamilyMember::query()
                ->where('family_id', $family->getKey())
                ->with('user')
                ->orderByRaw("CASE WHEN role = 'owner' THEN 0 WHEN role = 'editor' THEN 1 ELSE 2 END")
                ->orderBy('joined_at')
                ->get()
            : collect();

        $invitations = ($family instanceof Family && $isOwner)
            ? FamilyInvitation::query()
                ->where('family_id', $family->getKey())
                ->whereNull('accepted_at')
                ->where('expires_at', '>', now())
                ->latest()
                ->get()
            : collect();

        return [
            'membership' => $membership,
            'family' => $family,
            'isOwner' => $isOwner,
            'members' => $members,
            'invitations' => $invitations,
        ];
    }

    private function currentMembership(): ?FamilyMember
    {
        return app(FamilyAccessService::class)->membershipFor(auth()->id());
    }

    private function currentFamily(): ?Family
    {
        return $this->currentMembership()?->family;
    }

    private function isOwner(): bool
    {
        return $this->currentMembership()?->role === 'owner';
    }
}
