<?php

namespace App\Http\Controllers;

use App\Models\McpOAuthClient;
use App\Models\McpToken;
use App\Models\User;
use App\Services\Mcp\McpOAuthService;
use Filament\Facades\Filament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

class McpOAuthController extends Controller
{
    public function __construct(
        private readonly McpOAuthService $oauthService,
    ) {}

    public function protectedResourceMetadata(Request $request, ?string $path = null): JsonResponse
    {
        $trimmedPath = trim((string) $path, '/');
        $resourceUrl = $trimmedPath !== ''
            ? url('/'.$trimmedPath)
            : url('/mcp/purrbudget');

        return response()->json([
            'resource' => $resourceUrl,
            'authorization_servers' => [url('/')],
            'bearer_methods_supported' => ['header'],
            'scopes_supported' => ['mcp:use', 'mcp:read', 'mcp:write'],
        ], headers: [
            'Access-Control-Allow-Origin' => '*',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    public function authorizationServerMetadata(): JsonResponse
    {
        return response()->json([
            'issuer' => url('/'),
            'authorization_endpoint' => route('mcp.oauth.authorize'),
            'token_endpoint' => route('mcp.oauth.token'),
            'registration_endpoint' => route('mcp.oauth.register'),
            'revocation_endpoint' => route('mcp.oauth.revoke'),
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
            'code_challenge_methods_supported' => ['S256'],
            'scopes_supported' => ['mcp:use', 'mcp:read', 'mcp:write'],
        ], headers: [
            'Access-Control-Allow-Origin' => '*',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    public function register(Request $request): JsonResponse
    {
        $redirectUris = $request->input('redirect_uris');

        if (! is_array($redirectUris) || $redirectUris === []) {
            return response()->json([
                'error' => 'invalid_client_metadata',
                'error_description' => 'redirect_uris must be a non-empty array of valid URIs.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $clientName = is_string($request->input('client_name'))
            ? $request->input('client_name')
            : 'MCP Client';

        $authMethod = is_string($request->input('token_endpoint_auth_method'))
            ? $request->input('token_endpoint_auth_method')
            : 'none';

        try {
            $registered = $this->oauthService->registerClient(
                name: $clientName,
                redirectUris: $redirectUris,
                tokenEndpointAuthMethod: $authMethod,
                owner: null,
                isDynamic: true,
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'error' => 'invalid_redirect_uri',
                'error_description' => $exception->getMessage(),
            ], Response::HTTP_BAD_REQUEST);
        }

        $client = $registered['client'];

        $payload = [
            'client_id' => $client->client_id,
            'client_id_issued_at' => $client->created_at?->timestamp ?? now()->timestamp,
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => $client->grant_types,
            'response_types' => ['code'],
            'token_endpoint_auth_method' => $client->token_endpoint_auth_method,
        ];

        if ($registered['client_secret'] !== null) {
            $payload['client_secret'] = $registered['client_secret'];
            $payload['client_secret_expires_at'] = 0;
        }

        return response()->json($payload, Response::HTTP_CREATED, [
            'Cache-Control' => 'no-store',
        ]);
    }

    public function showAuthorize(Request $request): Response|RedirectResponse
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return redirect()->guest(Filament::getLoginUrl() ?? '/login');
        }

        app()->setLocale($user->preferredLocale());

        $validated = $this->validateAuthorizeParams($request);

        if ($validated instanceof Response) {
            return $validated;
        }

        /** @var McpOAuthClient $client */
        $client = $validated['client'];
        $redirectHost = parse_url($validated['redirect_uri'], PHP_URL_HOST) ?: $validated['redirect_uri'];
        $defaultAccessLevel = in_array('mcp:write', $validated['scopes'], true) ? 'read_write' : 'read';

        return response()->view('oauth.authorize', [
            'client' => $client,
            'user' => $user,
            'redirectHost' => $redirectHost,
            'redirectUri' => $validated['redirect_uri'],
            'state' => $validated['state'],
            'scope' => implode(' ', $validated['scopes']),
            'codeChallenge' => $validated['code_challenge'],
            'codeChallengeMethod' => $validated['code_challenge_method'],
            'resource' => $validated['resource'],
            'defaultAccessLevel' => $defaultAccessLevel,
        ]);
    }

    public function approveAuthorize(Request $request): Response|RedirectResponse
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return redirect()->guest(Filament::getLoginUrl() ?? '/login');
        }

        $validated = $this->validateAuthorizeParams($request);

        if ($validated instanceof Response) {
            return $validated;
        }

        /** @var McpOAuthClient $client */
        $client = $validated['client'];
        $redirectUri = $validated['redirect_uri'];
        $state = $validated['state'];

        if ($request->input('decision') !== 'approve') {
            return redirect()->away($this->appendQuery($redirectUri, array_filter([
                'error' => 'access_denied',
                'error_description' => 'The user denied the authorization request.',
                'state' => $state,
            ], static fn (mixed $value): bool => $value !== null && $value !== '')));
        }

        $accessLevel = $request->input('access_level') === 'read_write' ? 'read_write' : 'read';
        $abilities = $accessLevel === 'read_write'
            ? [McpToken::ABILITY_READ, McpToken::ABILITY_WRITE]
            : [McpToken::ABILITY_READ];

        $grantedScopes = $accessLevel === 'read_write'
            ? ['mcp:use', 'mcp:read', 'mcp:write']
            : ['mcp:use', 'mcp:read'];

        $code = $this->oauthService->createAuthorizationCode(
            client: $client,
            user: $user,
            redirectUri: $redirectUri,
            abilities: $abilities,
            scopes: $grantedScopes,
            codeChallenge: $validated['code_challenge'],
            codeChallengeMethod: $validated['code_challenge_method'],
            resource: $validated['resource'],
        );

        return redirect()->away($this->appendQuery($redirectUri, array_filter([
            'code' => $code,
            'state' => $state,
        ], static fn (mixed $value): bool => $value !== null && $value !== '')));
    }

    public function token(Request $request): JsonResponse
    {
        [$clientId, $clientSecret] = $this->extractClientCredentials($request);

        if ($clientId === null || $clientId === '') {
            return $this->oauthError('invalid_client', 'Missing client_id.', Response::HTTP_UNAUTHORIZED);
        }

        $client = McpOAuthClient::query()->where('client_id', $clientId)->first();

        if (! $client instanceof McpOAuthClient || ! $client->verifySecret($clientSecret)) {
            return $this->oauthError('invalid_client', 'Invalid client credentials.', Response::HTTP_UNAUTHORIZED);
        }

        $grantType = trim((string) $request->input('grant_type', ''));

        try {
            if ($grantType === 'authorization_code') {
                $code = trim((string) $request->input('code', ''));
                $redirectUri = trim((string) $request->input('redirect_uri', ''));
                $codeVerifier = is_string($request->input('code_verifier'))
                    ? trim((string) $request->input('code_verifier'))
                    : null;

                if ($code === '' || $redirectUri === '') {
                    return $this->oauthError('invalid_request', 'Missing code or redirect_uri.');
                }

                $tokens = $this->oauthService->exchangeAuthorizationCode(
                    client: $client,
                    plainCode: $code,
                    redirectUri: $redirectUri,
                    codeVerifier: $codeVerifier,
                );

                return response()->json($tokens, Response::HTTP_OK, [
                    'Cache-Control' => 'no-store',
                    'Pragma' => 'no-cache',
                ]);
            }

            if ($grantType === 'refresh_token') {
                $refreshToken = trim((string) $request->input('refresh_token', ''));

                if ($refreshToken === '') {
                    return $this->oauthError('invalid_request', 'Missing refresh_token.');
                }

                $tokens = $this->oauthService->exchangeRefreshToken($client, $refreshToken);

                return response()->json($tokens, Response::HTTP_OK, [
                    'Cache-Control' => 'no-store',
                    'Pragma' => 'no-cache',
                ]);
            }

            return $this->oauthError('unsupported_grant_type', 'Supported grant types are authorization_code and refresh_token.');
        } catch (InvalidArgumentException $exception) {
            return $this->oauthError('invalid_grant', $exception->getMessage());
        }
    }

    public function revoke(Request $request): JsonResponse
    {
        $token = trim((string) $request->input('token', ''));

        if ($token !== '') {
            $this->oauthService->revokeToken($token);
        }

        return response()->json(['revoked' => true]);
    }

    /**
     * @return Response|array{
     *     client: McpOAuthClient,
     *     redirect_uri: string,
     *     state: ?string,
     *     scopes: list<string>,
     *     code_challenge: ?string,
     *     code_challenge_method: ?string,
     *     resource: ?string
     * }
     */
    private function validateAuthorizeParams(Request $request): Response|array
    {
        $responseType = trim((string) $request->input('response_type', 'code'));
        $clientId = trim((string) $request->input('client_id', ''));
        $redirectUri = trim((string) $request->input('redirect_uri', ''));
        $state = is_string($request->input('state')) && trim((string) $request->input('state')) !== ''
            ? trim((string) $request->input('state'))
            : null;
        $codeChallenge = is_string($request->input('code_challenge')) && trim((string) $request->input('code_challenge')) !== ''
            ? trim((string) $request->input('code_challenge'))
            : null;
        $codeChallengeMethod = is_string($request->input('code_challenge_method')) && trim((string) $request->input('code_challenge_method')) !== ''
            ? strtoupper(trim((string) $request->input('code_challenge_method')))
            : ($codeChallenge !== null ? 'S256' : null);
        $resource = is_string($request->input('resource')) && trim((string) $request->input('resource')) !== ''
            ? trim((string) $request->input('resource'))
            : null;

        $client = $clientId !== ''
            ? McpOAuthClient::query()->where('client_id', $clientId)->first()
            : null;

        if (! $client instanceof McpOAuthClient) {
            return response('Unknown OAuth client_id.', Response::HTTP_BAD_REQUEST);
        }

        if ($redirectUri === '' || ! $client->allowsRedirectUri($redirectUri)) {
            return response('Invalid or unregistered redirect_uri.', Response::HTTP_BAD_REQUEST);
        }

        if ($responseType !== 'code') {
            return response('Unsupported response_type. Expected "code".', Response::HTTP_BAD_REQUEST);
        }

        if (! $client->isConfidential() && $codeChallenge === null) {
            return response('PKCE code_challenge (S256) is required for public OAuth clients.', Response::HTTP_BAD_REQUEST);
        }

        if ($codeChallenge !== null && $codeChallengeMethod !== 'S256') {
            return response('Only S256 code_challenge_method is supported.', Response::HTTP_BAD_REQUEST);
        }

        $rawScope = is_string($request->input('scope')) ? trim((string) $request->input('scope')) : '';
        $scopes = $rawScope !== ''
            ? array_values(array_filter(preg_split('/\s+/', $rawScope) ?: []))
            : ['mcp:use'];

        return [
            'client' => $client,
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'scopes' => $scopes,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => $codeChallengeMethod,
            'resource' => $resource,
        ];
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function extractClientCredentials(Request $request): array
    {
        $authHeader = (string) $request->header('Authorization', '');

        if (str_starts_with($authHeader, 'Basic ')) {
            $decoded = base64_decode(substr($authHeader, 6), true);

            if (is_string($decoded) && str_contains($decoded, ':')) {
                [$id, $secret] = explode(':', $decoded, 2);

                return [urldecode($id), urldecode($secret)];
            }
        }

        $clientId = is_string($request->input('client_id')) ? trim((string) $request->input('client_id')) : null;
        $clientSecret = is_string($request->input('client_secret')) ? (string) $request->input('client_secret') : null;

        return [$clientId, $clientSecret];
    }

    /**
     * @param  array<string, string>  $params
     */
    private function appendQuery(string $url, array $params): string
    {
        if ($params === []) {
            return $url;
        }

        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    private function oauthError(string $error, string $description, int $status = Response::HTTP_BAD_REQUEST): JsonResponse
    {
        return response()->json([
            'error' => $error,
            'error_description' => $description,
        ], $status, [
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ]);
    }
}
