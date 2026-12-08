<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id',
    'client_id',
    'client_secret_hash',
    'name',
    'redirect_uris',
    'grant_types',
    'token_endpoint_auth_method',
    'is_dynamic',
])]
#[Hidden(['client_secret_hash'])]
class McpOAuthClient extends Model
{
    protected $table = 'mcp_oauth_clients';

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(McpToken::class, 'oauth_client_id');
    }

    public function isConfidential(): bool
    {
        return filled($this->client_secret_hash);
    }

    public function allowsRedirectUri(string $redirectUri): bool
    {
        $allowed = is_array($this->redirect_uris) ? $this->redirect_uris : [];

        return in_array($redirectUri, $allowed, true);
    }

    public function verifySecret(?string $plainSecret): bool
    {
        if (! $this->isConfidential()) {
            return true;
        }

        if (! is_string($plainSecret) || $plainSecret === '') {
            return false;
        }

        return hash_equals((string) $this->client_secret_hash, hash('sha256', $plainSecret));
    }

    protected function casts(): array
    {
        return [
            'redirect_uris' => 'array',
            'grant_types' => 'array',
            'is_dynamic' => 'boolean',
        ];
    }
}
