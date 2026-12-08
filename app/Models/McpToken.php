<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'oauth_client_id',
    'name',
    'token_hash',
    'refresh_token_hash',
    'abilities',
    'last_used_at',
    'expires_at',
    'refresh_expires_at',
])]
#[Hidden(['token_hash', 'refresh_token_hash'])]
class McpToken extends Model
{
    public const ABILITY_READ = 'read';

    public const ABILITY_WRITE = 'write';

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function oauthClient(): BelongsTo
    {
        return $this->belongsTo(McpOAuthClient::class, 'oauth_client_id');
    }

    public function hasAbility(string $ability): bool
    {
        $abilities = is_array($this->abilities) ? $this->abilities : [];

        return in_array('*', $abilities, true) || in_array($ability, $abilities, true);
    }

    public function canRead(): bool
    {
        return $this->hasAbility(self::ABILITY_READ);
    }

    public function canWrite(): bool
    {
        return $this->hasAbility(self::ABILITY_WRITE);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    protected function casts(): array
    {
        return [
            'abilities' => 'array',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'refresh_expires_at' => 'datetime',
        ];
    }
}
