<?php

namespace App\Services\Family;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\FamilyMember;
use App\Models\SavingsGoal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class FamilyService
{
    public function createFamily(User $owner, string $name): Family
    {
        if (FamilyMember::query()->where('user_id', $owner->getKey())->exists()) {
            throw new RuntimeException(__('budget.family.already_in_family'));
        }

        return DB::transaction(function () use ($owner, $name): Family {
            $family = Family::query()->create([
                'name' => trim($name),
                'owner_id' => $owner->getKey(),
            ]);

            FamilyMember::query()->create([
                'family_id' => $family->getKey(),
                'user_id' => $owner->getKey(),
                'role' => 'owner',
                'joined_at' => now(),
            ]);

            return $family;
        });
    }

    public function renameFamily(Family $family, User $actor, string $name): Family
    {
        $this->assertOwner($family, $actor);

        $family->forceFill([
            'name' => trim($name),
        ])->save();

        return $family;
    }

    public function createInvitation(
        Family $family,
        User $actor,
        string $role = 'editor',
        int $expiresInDays = 7,
    ): FamilyInvitation {
        $this->assertOwner($family, $actor);

        $normalizedRole = in_array($role, ['editor', 'viewer'], true) ? $role : 'editor';

        return FamilyInvitation::query()->create([
            'family_id' => $family->getKey(),
            'invited_by' => $actor->getKey(),
            'token' => Str::random(48),
            'role' => $normalizedRole,
            'expires_at' => now()->addDays(max(1, $expiresInDays)),
        ]);
    }

    public function revokeInvitation(Family $family, User $actor, FamilyInvitation $invitation): void
    {
        $this->assertOwner($family, $actor);

        if ((int) $invitation->family_id !== (int) $family->getKey()) {
            return;
        }

        $invitation->delete();
    }

    public function acceptInvitation(FamilyInvitation $invitation, User $user): FamilyMember
    {
        if (! $invitation->isPending()) {
            throw new RuntimeException(__('budget.family.invite_invalid'));
        }

        if (FamilyMember::query()->where('user_id', $user->getKey())->exists()) {
            throw new RuntimeException(__('budget.family.already_in_family'));
        }

        return DB::transaction(function () use ($invitation, $user): FamilyMember {
            $freshInvitation = FamilyInvitation::query()
                ->whereKey($invitation->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $freshInvitation->isPending()) {
                throw new RuntimeException(__('budget.family.invite_invalid'));
            }

            $member = FamilyMember::query()->create([
                'family_id' => $freshInvitation->family_id,
                'user_id' => $user->getKey(),
                'role' => in_array($freshInvitation->role, ['editor', 'viewer'], true) ? $freshInvitation->role : 'editor',
                'joined_at' => now(),
            ]);

            $freshInvitation->forceFill([
                'accepted_at' => now(),
                'accepted_by' => $user->getKey(),
            ])->save();

            return $member;
        });
    }

    public function updateMemberRole(Family $family, User $actor, FamilyMember $member, string $role): void
    {
        $this->assertOwner($family, $actor);

        if ((int) $member->family_id !== (int) $family->getKey() || $member->role === 'owner') {
            return;
        }

        if (! in_array($role, ['editor', 'viewer'], true)) {
            return;
        }

        $member->forceFill(['role' => $role])->save();
    }

    public function removeMember(Family $family, User $actor, FamilyMember $member): void
    {
        $this->assertOwner($family, $actor);

        if ((int) $member->family_id !== (int) $family->getKey() || $member->role === 'owner') {
            return;
        }

        DB::transaction(function () use ($family, $member): void {
            $this->unshareUserEntitiesFromFamily((int) $member->user_id, (int) $family->getKey());
            $member->delete();
        });
    }

    public function leaveFamily(User $user): void
    {
        $membership = FamilyMember::query()
            ->where('user_id', $user->getKey())
            ->with('family')
            ->first();

        if (! $membership instanceof FamilyMember || ! $membership->family instanceof Family) {
            return;
        }

        if ($membership->role === 'owner') {
            throw new RuntimeException(__('budget.family.owner_cannot_leave'));
        }

        DB::transaction(function () use ($user, $membership): void {
            $this->unshareUserEntitiesFromFamily((int) $user->getKey(), (int) $membership->family_id);
            $membership->delete();
        });
    }

    public function deleteFamily(Family $family, User $actor): void
    {
        $this->assertOwner($family, $actor);

        DB::transaction(function () use ($family): void {
            $familyId = (int) $family->getKey();

            Account::query()->where('family_id', $familyId)->update(['family_id' => null]);
            Budget::query()->where('family_id', $familyId)->update(['family_id' => null]);
            SavingsGoal::query()->where('family_id', $familyId)->update(['family_id' => null]);

            FamilyInvitation::query()->where('family_id', $familyId)->delete();
            FamilyMember::query()->where('family_id', $familyId)->delete();
            $family->delete();
        });
    }

    private function unshareUserEntitiesFromFamily(int $userId, int $familyId): void
    {
        Account::query()->where('user_id', $userId)->where('family_id', $familyId)->update(['family_id' => null]);
        Budget::query()->where('user_id', $userId)->where('family_id', $familyId)->update(['family_id' => null]);
        SavingsGoal::query()->where('user_id', $userId)->where('family_id', $familyId)->update(['family_id' => null]);
    }

    private function assertOwner(Family $family, User $actor): void
    {
        if ((int) $family->owner_id !== (int) $actor->getKey()) {
            throw new RuntimeException(__('budget.family.only_owner_allowed'));
        }
    }
}
