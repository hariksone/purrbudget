<?php

use App\Http\Controllers\McpOAuthController;
use App\Http\Middleware\AuthenticateMcpToken;
use App\Mcp\Servers\PurrBudgetServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

Route::get('/.well-known/oauth-protected-resource', [McpOAuthController::class, 'protectedResourceMetadata'])
    ->name('mcp.oauth.protected-resource');

Route::get('/.well-known/oauth-protected-resource/{path}', [McpOAuthController::class, 'protectedResourceMetadata'])
    ->where('path', '.*')
    ->name('mcp.oauth.protected-resource.nested');

Route::get('/.well-known/oauth-authorization-server', [McpOAuthController::class, 'authorizationServerMetadata'])
    ->name('mcp.oauth.authorization-server');

Route::get('/.well-known/oauth-authorization-server/{path}', [McpOAuthController::class, 'authorizationServerMetadata'])
    ->where('path', '.*')
    ->name('mcp.oauth.authorization-server.nested');

Route::post('/oauth/register', [McpOAuthController::class, 'register'])
    ->middleware('throttle:20,1')
    ->name('mcp.oauth.register');

Route::middleware('web')->group(function (): void {
    Route::get('/oauth/authorize', [McpOAuthController::class, 'showAuthorize'])
        ->name('mcp.oauth.authorize');

    Route::post('/oauth/authorize', [McpOAuthController::class, 'approveAuthorize'])
        ->name('mcp.oauth.authorize.approve');
});

Route::post('/oauth/token', [McpOAuthController::class, 'token'])
    ->middleware('throttle:60,1')
    ->name('mcp.oauth.token');

Route::post('/oauth/revoke', [McpOAuthController::class, 'revoke'])
    ->middleware('throttle:60,1')
    ->name('mcp.oauth.revoke');

Mcp::web('/mcp/purrbudget', PurrBudgetServer::class)
    ->middleware([
        AuthenticateMcpToken::class,
        'throttle:60,1',
    ])
    ->name('mcp.purrbudget');

Mcp::local('purrbudget', PurrBudgetServer::class);
