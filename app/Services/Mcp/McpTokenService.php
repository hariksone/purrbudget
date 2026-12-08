<?php

namespace App\Services\Mcp;

use App\Models\McpToken;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

class McpTokenService
{
    public const TOKEN_PREFIX = 'purr_mcp_';

    /**
     * @param  array<int, string>  $abilities
     * @return array{token: McpToken, plain_text_token: string}
     */
    public function createToken(
        User $user,
        string $name,
        array $abilities = [McpToken::ABILITY_READ],
        ?CarbonInterface $expiresAt = null,
    ): array {
        $normalizedName = trim($name);

        if ($normalizedName === '') {
            $normalizedName = 'MCP Client';
        }

        $normalizedAbilities = $this->normalizeAbilities($abilities);
        $plainTextToken = self::TOKEN_PREFIX.Str::random(48);

        $token = McpToken::query()->create([
            'user_id' => $user->getKey(),
            'name' => Str::limit($normalizedName, 120, ''),
            'token_hash' => $this->hash($plainTextToken),
            'abilities' => $normalizedAbilities,
            'expires_at' => $expiresAt,
        ]);

        return [
            'token' => $token,
            'plain_text_token' => $plainTextToken,
        ];
    }

    public function findValidToken(?string $plainTextToken): ?McpToken
    {
        $trimmed = trim((string) $plainTextToken);

        if ($trimmed === '') {
            return null;
        }

        $token = McpToken::query()
            ->with('user')
            ->where('token_hash', $this->hash($trimmed))
            ->first();

        if (! $token instanceof McpToken) {
            return null;
        }

        if ($token->isExpired() || ! $token->user instanceof User) {
            return null;
        }

        return $token;
    }

    public function touchLastUsed(McpToken $token): void
    {
        if ($token->last_used_at !== null && $token->last_used_at->gt(now()->subMinute())) {
            return;
        }

        $token->forceFill([
            'last_used_at' => now(),
        ])->saveQuietly();
    }

    public function revoke(McpToken $token): void
    {
        $token->delete();
    }

    public function hash(string $plainTextToken): string
    {
        return hash('sha256', $plainTextToken);
    }

    /**
     * @param  array<int, string>  $abilities
     * @return array<int, string>
     */
    protected function normalizeAbilities(array $abilities): array
    {
        $allowed = [McpToken::ABILITY_READ, McpToken::ABILITY_WRITE];
        $filtered = array_values(array_unique(array_intersect($abilities, $allowed)));

        if ($filtered === []) {
            return [McpToken::ABILITY_READ];
        }

        if (in_array(McpToken::ABILITY_WRITE, $filtered, true) && ! in_array(McpToken::ABILITY_READ, $filtered, true)) {
            array_unshift($filtered, McpToken::ABILITY_READ);
        }

        return $filtered;
    }
}
