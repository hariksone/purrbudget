<?php

namespace Database\Factories;

use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<FamilyInvitation>
 */
class FamilyInvitationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'family_id' => Family::factory(),
            'invited_by' => User::factory(),
            'token' => Str::random(64),
            'role' => 'editor',
            'expires_at' => now()->addDays(7),
            'accepted_at' => null,
            'accepted_by' => null,
        ];
    }
}
