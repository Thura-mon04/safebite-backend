<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class ThrottleReminderRequests
{
    /** @var array<string, array{limit: int}> */
    private const POLICIES = [
        'create' => ['limit' => 5],
        'verification' => ['limit' => 10],
        'telegram' => ['limit' => 300],
    ];

    public function handle(Request $request, Closure $next, string $scope = 'device'): Response
    {
        if ($scope === 'device') {
            if ($this->attempts('device-ip', (string) $request->ip()) > 120) {
                return $this->tooManyRequests();
            }

            $token = $request->bearerToken();

            if ($token !== null && $this->attempts('device-token', hash('sha256', $token)) > 60) {
                return $this->tooManyRequests();
            }

            return $next($request);
        }

        $policy = self::POLICIES[$scope] ?? self::POLICIES['verification'];
        $attempts = $this->attempts($scope, (string) $request->ip());

        if ($attempts > $policy['limit']) {
            return $this->tooManyRequests();
        }

        return $next($request);
    }

    private function attempts(string $scope, string $identity): int
    {
        $key = 'safebite:reminders:rate:'.$scope.':'.hash('sha256', $identity);
        $cache = Cache::store('redis');
        $cache->add($key, 0, 60);

        return (int) $cache->increment($key);
    }

    private function tooManyRequests(): JsonResponse
    {
        return new JsonResponse([
            'success' => false,
            'message' => 'Too many reminder requests. Please retry shortly.',
        ], 429, ['Retry-After' => '60']);
    }
}
