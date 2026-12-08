<?php

namespace App\Mcp\Concerns;

use App\Models\McpToken;
use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

trait AuthorizesMcpRequests
{
    protected function resolveUser(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }

    protected function resolveToken(): ?McpToken
    {
        return app()->bound(McpToken::class) ? app(McpToken::class) : null;
    }

    protected function ensureWriteAllowed(): ?Response
    {
        $token = $this->resolveToken();

        if ($token instanceof McpToken && ! $token->canWrite()) {
            return Response::error('This MCP token is read-only. Create a Read & Write token in Profile -> AI / MCP Access to modify data.');
        }

        return null;
    }

    protected function normalizeScope(mixed $scope): string
    {
        $value = is_string($scope) ? strtolower(trim($scope)) : 'all';

        return in_array($value, ['all', 'mine', 'family'], true) ? $value : 'all';
    }
}
