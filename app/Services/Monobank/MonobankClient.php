<?php

namespace App\Services\Monobank;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class MonobankClient
{
    public function clientInfo(string $token): array
    {
        return Cache::remember(
            $this->clientInfoCacheKey($token),
            now()->addSeconds(65),
            fn (): array => $this->request($token)
                ->get('/personal/client-info')
                ->throw()
                ->json(),
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function statement(string $token, string $accountId, int $from, ?int $to = null): array
    {
        $path = "/personal/statement/{$accountId}/{$from}";

        if ($to !== null) {
            $path .= "/{$to}";
        }

        return $this->request($token)
            ->get($path)
            ->throw()
            ->json();
    }

    private function request(string $token): PendingRequest
    {
        return Http::baseUrl(config('services.monobank.base_url'))
            ->acceptJson()
            ->withHeader('X-Token', $token)
            ->connectTimeout(5)
            ->timeout(15);
    }

    private function clientInfoCacheKey(string $token): string
    {
        return 'monobank:client-info:'.hash('sha256', $token);
    }
}
