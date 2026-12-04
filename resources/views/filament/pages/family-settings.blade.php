<x-filament-panels::page>
    <style>
        .mur-family-card {
            border: 1px solid rgba(231, 229, 228, 0.9);
            border-radius: 24px;
            padding: 20px;
            background: #ffffff;
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.03);
        }

        .mur-family-card + .mur-family-card {
            margin-top: 16px;
        }

        .mur-family-title {
            margin: 0;
            font-size: 16px;
            font-weight: 700;
            color: #1c1917;
        }

        .mur-family-subtitle {
            margin: 6px 0 0;
            font-size: 13px;
            color: #57534e;
            line-height: 1.5;
        }

        .mur-family-list {
            margin-top: 14px;
            display: grid;
            gap: 10px;
        }

        .mur-family-row {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            border: 1px solid #e7e5e4;
            border-radius: 16px;
            padding: 12px 14px;
            background: #fafaf9;
        }

        .mur-family-badge {
            display: inline-flex;
            align-items: center;
            border-radius: 999px;
            padding: 3px 10px;
            font-size: 11px;
            font-weight: 700;
            color: #166534;
            background: #dcfce7;
        }

        .mur-family-badge--muted {
            color: #57534e;
            background: #e7e5e4;
        }

        .mur-family-btn {
            border: 1px solid #d6d3d1;
            border-radius: 999px;
            padding: 5px 12px;
            font-size: 12px;
            font-weight: 600;
            color: #1c1917;
            background: #ffffff;
            cursor: pointer;
        }

        .mur-family-btn--danger {
            border-color: #fecaca;
            color: #b91c1c;
            background: #fef2f2;
        }

        .mur-family-link {
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 12px;
            color: #44403c;
            word-break: break-all;
        }
    </style>

    @if (! $family)
        <div class="mur-family-card">
            <h3 class="mur-family-title">{{ __('budget.family.empty_title') }}</h3>
            <p class="mur-family-subtitle">{{ __('budget.family.empty_description') }}</p>
        </div>
    @else
        <div class="mur-family-card">
            <div style="display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap">
                <div>
                    <h3 class="mur-family-title">{{ $family->name }}</h3>
                    <p class="mur-family-subtitle">{{ __('budget.family.how_sharing_works') }}</p>
                </div>
                <span class="mur-family-badge">
                    {{ __('budget.family.roles.'.$membership->role) }}
                </span>
            </div>
        </div>

        <div class="mur-family-card">
            <h3 class="mur-family-title">{{ __('budget.family.members_heading') }} ({{ $members->count() }})</h3>

            <div class="mur-family-list">
                @foreach ($members as $member)
                    <div class="mur-family-row">
                        <div>
                            <div style="font-size: 14px; font-weight: 700; color: #1c1917">
                                {{ $member->user?->name }}
                            </div>
                            <div style="font-size: 12px; color: #78716c; margin-top: 2px">
                                @if ($member->user?->telegram_username)
                                    &#64;{{ $member->user->telegram_username }} ·
                                @elseif ($member->user?->hasDeliverableEmail())
                                    {{ $member->user->email }} ·
                                @endif
                                {{ __('budget.family.joined_at', ['date' => $member->joined_at->format('d.m.Y')]) }}
                            </div>
                        </div>

                        <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap">
                            <span @class([
                                'mur-family-badge',
                                'mur-family-badge--muted' => $member->role === 'viewer',
                            ])>
                                {{ __('budget.family.roles.'.$member->role) }}
                            </span>

                            @if ($isOwner && $member->role !== 'owner')
                                <button
                                    type="button"
                                    class="mur-family-btn"
                                    wire:click="toggleMemberRole({{ $member->getKey() }})"
                                >
                                    {{ $member->role === 'editor' ? __('budget.family.make_viewer') : __('budget.family.make_editor') }}
                                </button>

                                <button
                                    type="button"
                                    class="mur-family-btn mur-family-btn--danger"
                                    wire:click="removeMember({{ $member->getKey() }})"
                                >
                                    {{ __('budget.family.remove_member') }}
                                </button>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        @if ($isOwner)
            <div class="mur-family-card">
                <h3 class="mur-family-title">{{ __('budget.family.invitations_heading') }}</h3>
                <p class="mur-family-subtitle">{{ __('budget.family.invitations_description') }}</p>

                @if ($invitations->isEmpty())
                    <p class="mur-family-subtitle" style="margin-top: 12px">{{ __('budget.family.no_active_invites') }}</p>
                @else
                    <div class="mur-family-list">
                        @foreach ($invitations as $invitation)
                            @php($inviteUrl = route('family.invitations.show', ['token' => $invitation->token]))
                            <div
                                class="mur-family-row"
                                x-data="{ copied: false }"
                            >
                                <div style="min-width: 0; flex: 1 1 260px">
                                    <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 4px">
                                        <span class="mur-family-badge">
                                            {{ __('budget.family.roles.'.$invitation->role) }}
                                        </span>
                                        <span style="font-size: 12px; color: #78716c">
                                            {{ __('budget.family.expires_at', ['date' => $invitation->expires_at->format('d.m.Y H:i')]) }}
                                        </span>
                                    </div>
                                    <div class="mur-family-link">{{ $inviteUrl }}</div>
                                </div>

                                <div style="display: flex; align-items: center; gap: 8px">
                                    <button
                                        type="button"
                                        class="mur-family-btn"
                                        x-on:click="navigator.clipboard.writeText(@js($inviteUrl)); copied = true; setTimeout(() => copied = false, 2000)"
                                    >
                                        <span x-text="copied ? @js(__('budget.family.copied')) : @js(__('budget.family.copy_link'))"></span>
                                    </button>
                                    <button
                                        type="button"
                                        class="mur-family-btn mur-family-btn--danger"
                                        wire:click="revokeInvitation({{ $invitation->getKey() }})"
                                    >
                                        {{ __('budget.family.revoke_invite') }}
                                    </button>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        @endif
    @endif
</x-filament-panels::page>
