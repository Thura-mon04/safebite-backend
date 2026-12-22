<?php

namespace App\Http\Middleware;

use App\Services\ReminderSubscriptionStore;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateReminderDevice
{
    public function __construct(private readonly ReminderSubscriptionStore $subscriptions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        $subscription = is_string($token) ? $this->subscriptions->findByDeviceToken($token) : null;

        if ($subscription === null) {
            return new JsonResponse([
                'success' => false,
                'message' => 'The reminder device token is invalid or expired.',
            ], 401);
        }

        $request->attributes->set('reminder_subscription', $subscription);

        return $next($request);
    }
}
