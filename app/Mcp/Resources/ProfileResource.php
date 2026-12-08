<?php

namespace App\Mcp\Resources;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Services\Family\FamilyAccessService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('user_profile')]
#[Title('User Financial Profile')]
#[Description('Authenticated PurrBudget user profile: preferred base currency, locale, timezone, family group, and role.')]
#[Uri('purrbudget://profile')]
#[MimeType('application/json')]
class ProfileResource extends Resource
{
    use AuthorizesMcpRequests;

    public function __construct(
        private readonly FamilyAccessService $familyAccessService,
    ) {}

    public function handle(Request $request): Response
    {
        $user = $this->resolveUser($request);

        if ($user === null) {
            return Response::error('Unauthenticated request.');
        }

        $membership = $this->familyAccessService->membershipFor($user);
        $token = $this->resolveToken();

        $payload = [
            'user' => [
                'id' => (int) $user->getKey(),
                'name' => (string) $user->name,
                'base_currency' => $user->preferredBaseCurrency(),
                'locale' => $user->preferredLocale(),
                'timezone' => $user->preferredTimezone(),
            ],
            'family' => $membership !== null ? [
                'id' => (int) $membership->family_id,
                'name' => $membership->family?->name,
                'role' => (string) $membership->role,
                'can_edit_family_resources' => $this->familyAccessService->canEditFamilyResources($user),
            ] : null,
            'mcp_access' => [
                'token_name' => $token?->name,
                'can_write' => $token !== null ? $token->canWrite() : true,
            ],
        ];

        return Response::text((string) json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT,
        ));
    }
}
