<?php

use App\Filament\Pages\Auth\EditProfile;
use App\Models\Account;
use App\Models\McpOAuthClient;
use App\Models\McpToken;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function makePkcePair(): array
{
    $verifier = str_repeat('a', 64);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    return [$verifier, $challenge];
}

it('advertises OAuth 2.1 discovery metadata and resource_metadata in 401 WWW-Authenticate header', function (): void {
    $response = $this->postJson('/mcp/purrbudget', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [],
    ])->assertUnauthorized();

    expect((string) $response->headers->get('WWW-Authenticate'))
        ->toContain('resource_metadata=')
        ->toContain('/.well-known/oauth-protected-resource/mcp/purrbudget');

    $this->getJson('/.well-known/oauth-protected-resource/mcp/purrbudget')
        ->assertOk()
        ->assertJsonPath('resource', url('/mcp/purrbudget'))
        ->assertJsonPath('authorization_servers.0', url('/'))
        ->assertJsonPath('bearer_methods_supported.0', 'header');

    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertJsonPath('issuer', url('/'))
        ->assertJsonPath('authorization_endpoint', route('mcp.oauth.authorize'))
        ->assertJsonPath('token_endpoint', route('mcp.oauth.token'))
        ->assertJsonPath('registration_endpoint', route('mcp.oauth.register'))
        ->assertJsonPath('revocation_endpoint', route('mcp.oauth.revoke'))
        ->assertJsonPath('code_challenge_methods_supported.0', 'S256');
});

it('completes full Dynamic Client Registration, PKCE authorization, token exchange, MCP call, refresh rotation, and revocation', function (): void {
    $user = User::factory()->create(['base_currency' => 'UAH']);
    Account::factory()->for($user)->create([
        'name' => 'Gemini Test Card',
        'currency' => 'UAH',
        'opening_balance' => 3500,
    ]);

    $redirectUri = 'https://gemini.google.com/oauth/callback';

    // Reject insecure non-localhost HTTP redirect_uri
    $this->postJson('/oauth/register', [
        'client_name' => 'Bad Client',
        'redirect_uris' => ['http://evil.example.com/callback'],
    ])->assertStatus(400);

    // 1. Dynamic client registration
    $reg = $this->postJson('/oauth/register', [
        'client_name' => 'Google Gemini',
        'redirect_uris' => [$redirectUri],
        'token_endpoint_auth_method' => 'none',
    ])
        ->assertCreated()
        ->assertJsonPath('client_name', 'Google Gemini')
        ->assertJsonPath('token_endpoint_auth_method', 'none');

    $clientId = (string) $reg->json('client_id');
    [$verifier, $challenge] = makePkcePair();

    $authorizeQuery = http_build_query([
        'response_type' => 'code',
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'state' => 'xyz-state-123',
        'scope' => 'mcp:use',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
    ]);

    // 2. Guest is redirected to login
    $this->get('/oauth/authorize?'.$authorizeQuery)
        ->assertRedirect();

    // 3. Authenticated user sees consent page
    $this->actingAs($user)
        ->get('/oauth/authorize?'.$authorizeQuery)
        ->assertOk()
        ->assertSee('Google Gemini')
        ->assertSee('gemini.google.com');

    // Deny redirects with access_denied
    $deny = $this->actingAs($user)->post('/oauth/authorize', [
        'response_type' => 'code',
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'state' => 'xyz-state-123',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'decision' => 'deny',
    ])->assertRedirect();

    expect((string) $deny->headers->get('Location'))
        ->toContain('error=access_denied')
        ->toContain('state=xyz-state-123');

    // 4. Approve with read-only access
    $approve = $this->actingAs($user)->post('/oauth/authorize', [
        'response_type' => 'code',
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'state' => 'xyz-state-123',
        'scope' => 'mcp:use',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'access_level' => 'read',
        'decision' => 'approve',
    ])->assertRedirect();

    $location = (string) $approve->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $callbackParams);

    expect($callbackParams['state'] ?? null)->toBe('xyz-state-123')
        ->and($callbackParams['code'] ?? null)->not->toBeEmpty();

    $authCode = (string) $callbackParams['code'];

    // 5. Wrong PKCE verifier fails
    $this->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'code' => $authCode,
        'redirect_uri' => $redirectUri,
        'code_verifier' => str_repeat('b', 64),
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    // Valid PKCE exchange succeeds
    $tokenResponse = $this->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'code' => $authCode,
        'redirect_uri' => $redirectUri,
        'code_verifier' => $verifier,
    ])
        ->assertOk()
        ->assertJsonPath('token_type', 'Bearer');

    $accessToken = (string) $tokenResponse->json('access_token');
    $refreshToken = (string) $tokenResponse->json('refresh_token');

    expect($accessToken)->not->toBeEmpty()
        ->and($refreshToken)->not->toBeEmpty();

    // Replaying authorization code fails
    $this->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'code' => $authCode,
        'redirect_uri' => $redirectUri,
        'code_verifier' => $verifier,
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    // 6. Access token works on /mcp/purrbudget
    $this->withHeaders([
        'Authorization' => 'Bearer '.$accessToken,
        'Accept' => 'application/json, text/event-stream',
    ])->postJson('/mcp/purrbudget', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'list_accounts',
            'arguments' => [],
        ],
    ])
        ->assertOk()
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.accounts.0.name', 'Gemini Test Card');

    // 7. Refresh token rotates credentials
    $refreshed = $this->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $clientId,
        'refresh_token' => $refreshToken,
    ])->assertOk();

    $newAccessToken = (string) $refreshed->json('access_token');
    $newRefreshToken = (string) $refreshed->json('refresh_token');

    expect($newAccessToken)->not->toBe($accessToken)
        ->and($newRefreshToken)->not->toBe($refreshToken)
        ->and(McpToken::query()->where('user_id', $user->getKey())->count())->toBe(1);

    // Old access token is now invalid, new one works
    $this->withHeaders([
        'Authorization' => 'Bearer '.$accessToken,
        'Accept' => 'application/json, text/event-stream',
    ])->postJson('/mcp/purrbudget', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/list',
        'params' => [],
    ])->assertUnauthorized();

    $this->withHeaders([
        'Authorization' => 'Bearer '.$newAccessToken,
        'Accept' => 'application/json, text/event-stream',
    ])->postJson('/mcp/purrbudget', [
        'jsonrpc' => '2.0',
        'id' => 3,
        'method' => 'tools/list',
        'params' => [],
    ])->assertOk();

    // 8. Revocation invalidates token immediately
    $this->post('/oauth/revoke', ['token' => $newAccessToken])->assertOk();

    $this->withHeaders([
        'Authorization' => 'Bearer '.$newAccessToken,
        'Accept' => 'application/json, text/event-stream',
    ])->postJson('/mcp/purrbudget', [
        'jsonrpc' => '2.0',
        'id' => 4,
        'method' => 'tools/list',
        'params' => [],
    ])->assertUnauthorized();
});

it('creates manual confidential OAuth client in EditProfile and authenticates token exchange with Client ID and Secret', function (): void {
    $user = User::factory()->create();
    $redirectUri = 'https://gemini.google.com/apps/oauth/callback';

    $this->actingAs($user);

    $component = Livewire::test(EditProfile::class)
        ->callAction(TestAction::make('createOAuthClient')->schemaComponent('mcp_access'), [
            'name' => 'Gemini Custom App',
            'redirect_uri' => $redirectUri,
        ])
        ->assertHasNoActionErrors();

    $clientId = (string) $component->get('freshOAuthClientId');
    $clientSecret = (string) $component->get('freshOAuthClientSecret');

    $client = McpOAuthClient::query()->where('client_id', $clientId)->first();

    expect($client)->not->toBeNull()
        ->and($client->isConfidential())->toBeTrue()
        ->and($client->is_dynamic)->toBeFalse()
        ->and($clientSecret)->toStartWith('purr_secret_');

    [$verifier, $challenge] = makePkcePair();

    $approve = $this->actingAs($user)->post('/oauth/authorize', [
        'response_type' => 'code',
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'access_level' => 'read_write',
        'decision' => 'approve',
    ])->assertRedirect();

    parse_str((string) parse_url((string) $approve->headers->get('Location'), PHP_URL_QUERY), $callbackParams);
    $authCode = (string) $callbackParams['code'];

    // Wrong client_secret rejected with 401
    $this->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'client_secret' => 'wrong-secret',
        'code' => $authCode,
        'redirect_uri' => $redirectUri,
        'code_verifier' => $verifier,
    ])->assertUnauthorized()->assertJsonPath('error', 'invalid_client');

    // Valid client_secret succeeds via Basic auth header
    $tokenResponse = $this->withHeaders([
        'Authorization' => 'Basic '.base64_encode("{$clientId}:{$clientSecret}"),
    ])->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $authCode,
        'redirect_uri' => $redirectUri,
        'code_verifier' => $verifier,
    ])->assertOk();

    expect((string) $tokenResponse->json('access_token'))->not->toBeEmpty()
        ->and((string) $tokenResponse->json('scope'))->toContain('mcp:write');

    // Deleting OAuth client from Profile works
    $component->call('deleteOAuthClient', $client->getKey());

    expect(McpOAuthClient::query()->whereKey($client->getKey())->exists())->toBeFalse();
});
