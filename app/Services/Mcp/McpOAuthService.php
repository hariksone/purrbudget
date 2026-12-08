<?php

namespace App\Services\Mcp;

use App\Models\McpOAuthAuthorizationCode;
use App\Models\McpOAuthClient;
use App\Models\McpToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class McpOAuthService
{
    public const ACCESS_TOKEN_TTL_SECONDS = 604800; // 7 days

    public const REFRESH_TOKEN_TTL_DAYS = 90;

    public const AUTH_CODE_TTL_MINUTES = 5;

    public const REFRESH_TOKEN_PREFIX = 'purr_rt_';

    /**
     * @param  array<int, string>  $redirectUris
     * @return array{client: McpOAuthClient, client_secret: ?string}
     */
    public function registerClient(
        string $name,
        array $redirectUris,
        string $tokenEndpointAuthMethod = 'none',
        ?User $owner = null,
        bool $isDynamic = true,
    ): array {
        $normalizedName = Str::limit(trim($name) !== '' ? trim($name) : 'MCP OAuth Client', 120, '');
        $validatedUris = [];

        foreach ($redirectUris as $uri) {
            if (! is_string($uri)) {
                continue;
            }

            $trimmed = trim($uri);

            if ($trimmed === '' || ! $this->isValidRedirectUri($trimmed)) {
                throw new InvalidArgumentException("Invalid redirect_uri [{$trimmed}]. Only https:// or http://localhost loopback URIs without fragments are allowed.");
            }

            $validatedUris[] = $trimmed;
        }

        $validatedUris = array_values(array_unique($validatedUris));

        if ($validatedUris === []) {
            throw new InvalidArgumentException('At least one valid redirect_uri is required.');
        }

        $authMethod = in_array($tokenEndpointAuthMethod, ['none', 'client_secret_basic', 'client_secret_post'], true)
            ? $tokenEndpointAuthMethod
            : 'none';

        $plainSecret = null;
        $secretHash = null;

        if ($authMethod !== 'none') {
            $plainSecret = 'purr_secret_'.Str::random(48);
            $secretHash = hash('sha256', $plainSecret);
        }

        $client = McpOAuthClient::query()->create([
            'user_id' => $owner?->getKey(),
            'client_id' => 'purr_oauth_'.Str::random(32),
            'client_secret_hash' => $secretHash,
            'name' => $normalizedName,
            'redirect_uris' => $validatedUris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_method' => $authMethod,
            'is_dynamic' => $isDynamic,
        ]);

        return [
            'client' => $client,
            'client_secret' => $plainSecret,
        ];
    }

    /**
     * @param  array<int, string>  $abilities
     * @param  array<int, string>  $scopes
     */
    public function createAuthorizationCode(
        McpOAuthClient $client,
        User $user,
        string $redirectUri,
        array $abilities,
        array $scopes,
        ?string $codeChallenge = null,
        ?string $codeChallengeMethod = null,
        ?string $resource = null,
    ): string {
        $plainCode = 'purr_code_'.Str::random(48);

        McpOAuthAuthorizationCode::query()->create([
            'code_hash' => hash('sha256', $plainCode),
            'oauth_client_id' => $client->getKey(),
            'user_id' => $user->getKey(),
            'redirect_uri' => $redirectUri,
            'abilities' => $this->normalizeAbilities($abilities),
            'scopes' => $scopes !== [] ? array_values(array_unique($scopes)) : ['mcp:use'],
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => $codeChallengeMethod,
            'resource' => $resource,
            'expires_at' => now()->addMinutes(self::AUTH_CODE_TTL_MINUTES),
        ]);

        return $plainCode;
    }

    /**
     * @return array{access_token: string, refresh_token: string, token_type: string, expires_in: int, scope: string}
     */
    public function exchangeAuthorizationCode(
        McpOAuthClient $client,
        string $plainCode,
        string $redirectUri,
        ?string $codeVerifier = null,
    ): array {
        return DB::transaction(function () use ($client, $plainCode, $redirectUri, $codeVerifier): array {
            $code = McpOAuthAuthorizationCode::query()
                ->where('code_hash', hash('sha256', $plainCode))
                ->lockForUpdate()
                ->first();

            if (! $code instanceof McpOAuthAuthorizationCode) {
                throw new InvalidArgumentException('Invalid authorization code.');
            }

            if ($code->isUsed() || $code->isExpired()) {
                throw new InvalidArgumentException('Authorization code has expired or was already used.');
            }

            if ((int) $code->oauth_client_id !== (int) $client->getKey()) {
                throw new InvalidArgumentException('Authorization code does not belong to this client.');
            }

            if (! hash_equals((string) $code->redirect_uri, $redirectUri)) {
                throw new InvalidArgumentException('redirect_uri mismatch.');
            }

            if (filled($code->code_challenge) || ! $client->isConfidential()) {
                if (! is_string($codeVerifier) || $codeVerifier === '' || ! filled($code->code_challenge)) {
                    throw new InvalidArgumentException('PKCE code_verifier is required.');
                }

                if (! $this->verifyPkceS256($codeVerifier, (string) $code->code_challenge)) {
                    throw new InvalidArgumentException('PKCE verification failed.');
                }
            }

            $code->forceFill([
                'used_at' => now(),
            ])->save();

            $accessToken = McpTokenService::TOKEN_PREFIX.Str::random(48);
            $refreshToken = self::REFRESH_TOKEN_PREFIX.Str::random(56);
            $abilities = is_array($code->abilities) ? $code->abilities : [McpToken::ABILITY_READ];
            $scopes = is_array($code->scopes) && $code->scopes !== [] ? $code->scopes : ['mcp:use'];

            McpToken::query()->create([
                'user_id' => $code->user_id,
                'oauth_client_id' => $client->getKey(),
                'name' => Str::limit($client->name, 120, ''),
                'token_hash' => hash('sha256', $accessToken),
                'refresh_token_hash' => hash('sha256', $refreshToken),
                'abilities' => $this->normalizeAbilities($abilities),
                'expires_at' => now()->addSeconds(self::ACCESS_TOKEN_TTL_SECONDS),
                'refresh_expires_at' => now()->addDays(self::REFRESH_TOKEN_TTL_DAYS),
            ]);

            return [
                'access_token' => $accessToken,
                'refresh_token' => $refreshToken,
                'token_type' => 'Bearer',
                'expires_in' => self::ACCESS_TOKEN_TTL_SECONDS,
                'scope' => implode(' ', $scopes),
            ];
        });
    }

    /**
     * @return array{access_token: string, refresh_token: string, token_type: string, expires_in: int, scope: string}
     */
    public function exchangeRefreshToken(
        McpOAuthClient $client,
        string $plainRefreshToken,
    ): array {
        return DB::transaction(function () use ($client, $plainRefreshToken): array {
            $token = McpToken::query()
                ->where('refresh_token_hash', hash('sha256', $plainRefreshToken))
                ->lockForUpdate()
                ->first();

            if (! $token instanceof McpToken || (int) $token->oauth_client_id !== (int) $client->getKey()) {
                throw new InvalidArgumentException('Invalid refresh token.');
            }

            if ($token->refresh_expires_at !== null && $token->refresh_expires_at->isPast()) {
                throw new InvalidArgumentException('Refresh token has expired.');
            }

            $newAccessToken = McpTokenService::TOKEN_PREFIX.Str::random(48);
            $newRefreshToken = self::REFRESH_TOKEN_PREFIX.Str::random(56);

            $token->forceFill([
                'token_hash' => hash('sha256', $newAccessToken),
                'refresh_token_hash' => hash('sha256', $newRefreshToken),
                'expires_at' => now()->addSeconds(self::ACCESS_TOKEN_TTL_SECONDS),
                'refresh_expires_at' => now()->addDays(self::REFRESH_TOKEN_TTL_DAYS),
            ])->save();

            $scopes = $token->canWrite()
                ? ['mcp:use', 'mcp:read', 'mcp:write']
                : ['mcp:use', 'mcp:read'];

            return [
                'access_token' => $newAccessToken,
                'refresh_token' => $newRefreshToken,
                'token_type' => 'Bearer',
                'expires_in' => self::ACCESS_TOKEN_TTL_SECONDS,
                'scope' => implode(' ', $scopes),
            ];
        });
    }

    public function revokeToken(string $plainToken): void
    {
        $trimmed = trim($plainToken);

        if ($trimmed === '') {
            return;
        }

        $hash = hash('sha256', $trimmed);

        McpToken::query()
            ->where('token_hash', $hash)
            ->orWhere('refresh_token_hash', $hash)
            ->delete();
    }

    public function isValidRedirectUri(string $uri): bool
    {
        if (str_contains($uri, '#') || strlen($uri) > 500) {
            return false;
        }

        $parts = parse_url($uri);

        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($host === '') {
            return false;
        }

        if ($scheme === 'https') {
            return true;
        }

        if ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
            return true;
        }

        return false;
    }

    public function verifyPkceS256(string $verifier, string $challenge): bool
    {
        if (strlen($verifier) < 43 || strlen($verifier) > 128) {
            return false;
        }

        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return hash_equals($challenge, $computed);
    }

    /**
     * @param  array<int, string>  $abilities
     * @return array<int, string>
     */
    private function normalizeAbilities(array $abilities): array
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
