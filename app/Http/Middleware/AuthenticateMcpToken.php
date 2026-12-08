<?php

namespace App\Http\Middleware;

use App\Models\McpToken;
use App\Models\User;
use App\Services\Mcp\McpTokenService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMcpToken
{
    public function __construct(
        protected McpTokenService $tokenService,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->tokenService->findValidToken($request->bearerToken());

        if (! $token instanceof McpToken || ! $token->user instanceof User) {
            return response()->json([
                'message' => 'Unauthorized MCP token.',
            ], Response::HTTP_UNAUTHORIZED, [
                'WWW-Authenticate' => 'Bearer realm="PurrBudget MCP"',
            ]);
        }

        $user = $token->user;
        $previousLocale = app()->getLocale();

        Auth::setUser($user);
        $request->setUserResolver(static fn (): User => $user);
        $request->attributes->set('mcp_token', $token);
        app()->instance(McpToken::class, $token);
        app()->setLocale($user->preferredLocale());

        $this->tokenService->touchLastUsed($token);

        try {
            return $next($request);
        } finally {
            app()->forgetInstance(McpToken::class);
            app()->setLocale($previousLocale);
        }
    }
}
