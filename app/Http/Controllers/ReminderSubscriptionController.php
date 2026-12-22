<?php

namespace App\Http\Controllers;

use App\Http\Requests\ChangeReminderChannelRequest;
use App\Http\Requests\ConfirmReminderEmailOtpRequest;
use App\Http\Requests\StoreReminderSubscriptionRequest;
use App\Http\Requests\UpdateReminderSubscriptionRequest;
use App\Services\ReminderDeliveryService;
use App\Services\ReminderSubscriptionStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ReminderSubscriptionController extends Controller
{
    public function __construct(
        private readonly ReminderSubscriptionStore $subscriptions,
        private readonly ReminderDeliveryService $delivery,
    ) {}

    public function store(StoreReminderSubscriptionRequest $request): JsonResponse
    {
        $data = $request->validated();

        if ($data['channel'] === 'email' && ! $this->delivery->emailConfigured()) {
            return $this->unavailable('Email delivery is not configured.');
        }

        if ($data['channel'] === 'telegram' && ! $this->delivery->telegramConfigured()) {
            return $this->unavailable('Telegram delivery is not configured.');
        }

        $created = $this->subscriptions->create([
            'channel' => $data['channel'],
            'email' => $data['email'] ?? null,
            'timezone' => $data['timezone'],
        ]);
        $otpExpiresInSeconds = null;

        try {
            if ($data['channel'] === 'email') {
                $otpChallenge = $this->subscriptions->issueEmailOtp((string) $created['subscription']['id']);

                if ($otpChallenge === null || $otpChallenge['status'] !== 'sent') {
                    $this->subscriptions->delete((string) $created['subscription']['id']);

                    return $this->unavailable('The email verification code could not be created.');
                }

                $this->delivery->sendEmailOtp($otpChallenge['email'], $otpChallenge['otp']);
                $otpExpiresInSeconds = $otpChallenge['expires_in_seconds'];
            } else {
                $startUrl = $this->delivery->telegramStartUrl($created['verification_token']);

                if ($startUrl === null) {
                    $this->subscriptions->delete((string) $created['subscription']['id']);

                    return $this->unavailable('Telegram delivery is not configured.');
                }
            }
        } catch (Throwable) {
            $this->subscriptions->delete((string) $created['subscription']['id']);

            return $this->unavailable('The reminder channel could not be started.');
        }

        $result = [
            'subscription_id' => $created['subscription']['id'],
            'device_token' => $created['device_token'],
            'channel' => $data['channel'],
            'verification_status' => 'pending',
            'enabled' => false,
        ];

        if ($data['channel'] === 'telegram') {
            $result['telegram_start_url'] = $startUrl;
        } else {
            $result['otp_expires_in_seconds'] = $otpExpiresInSeconds;
        }

        return response()->json(['success' => true, 'data' => $result], 201);
    }

    public function current(Request $request): JsonResponse
    {
        if ($this->hasUnexpectedInput($request, [])) {
            return $this->unexpectedInput();
        }

        $subscription = $this->currentSubscription($request);

        return response()->json(['success' => true, 'data' => [
            'channel' => $subscription['channel'],
            'verification_status' => $subscription['verification_status'],
            'enabled' => $subscription['enabled'],
            'timezone' => $subscription['timezone'],
            'pending_channel' => $subscription['pending_channel'] ?? null,
            'pending_verification_status' => ($subscription['pending_channel'] ?? null) === null ? null : 'pending',
        ]]);
    }

    public function update(UpdateReminderSubscriptionRequest $request): JsonResponse
    {
        $subscription = $this->currentSubscription($request);
        $changes = $request->validated();

        if (array_key_exists('enabled', $changes)) {
            $changes['enabled'] = filter_var($changes['enabled'], FILTER_VALIDATE_BOOLEAN);
        }

        $updated = $this->subscriptions->update((string) $subscription['id'], $changes);

        if ($updated === null) {
            return response()->json([
                'success' => false,
                'message' => 'Verify the selected reminder channel before enabling reminders.',
            ], 409);
        }

        return response()->json(['success' => true, 'data' => [
            'channel' => $updated['channel'],
            'verification_status' => $updated['verification_status'],
            'enabled' => $updated['enabled'],
            'timezone' => $updated['timezone'],
            'pending_channel' => $updated['pending_channel'] ?? null,
            'pending_verification_status' => ($updated['pending_channel'] ?? null) === null ? null : 'pending',
        ]]);
    }

    public function logIntake(Request $request): Response
    {
        if ($request->all() !== []) {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint does not accept intake details.',
            ], 422);
        }

        $subscription = $this->currentSubscription($request);
        $this->subscriptions->logIntake((string) $subscription['id']);

        return response()->noContent();
    }

    public function resendVerification(Request $request): JsonResponse
    {
        if ($this->hasUnexpectedInput($request, [])) {
            return $this->unexpectedInput();
        }

        $subscription = $this->currentSubscription($request);

        if (($subscription['pending_channel'] ?? null) === null && $subscription['verification_status'] === 'verified') {
            return response()->json(['success' => false, 'message' => 'This reminder channel is already verified.'], 409);
        }

        $channel = $subscription['pending_channel'] ?? $subscription['channel'];

        if ($channel === 'email') {
            if (! $this->delivery->emailConfigured()) {
                return $this->unavailable('Email delivery is not configured.');
            }

            $otpChallenge = $this->subscriptions->issueEmailOtp((string) $subscription['id']);

            if ($otpChallenge === null) {
                return response()->json(['success' => false, 'message' => 'The email verification request is unavailable.'], 409);
            }

            if ($otpChallenge['status'] === 'cooldown') {
                return $this->emailOtpCooldownResponse($otpChallenge['retry_after']);
            }

            try {
                $this->delivery->sendEmailOtp($otpChallenge['email'], $otpChallenge['otp']);
            } catch (Throwable) {
                return $this->unavailable('The verification code email could not be sent.');
            }

            return response()->json(['success' => true, 'data' => [
                'channel' => 'email',
                'verification_status' => 'pending',
                'otp_expires_in_seconds' => $otpChallenge['expires_in_seconds'],
            ]], 202);
        }

        if (! $this->delivery->telegramConfigured()) {
            return $this->unavailable('Telegram delivery is not configured.');
        }

        $verification = $this->subscriptions->refreshVerification((string) $subscription['id']);

        if ($verification === null) {
            return response()->json(['success' => false, 'message' => 'The verification request is unavailable.'], 409);
        }

        return response()->json(['success' => true, 'data' => [
            'channel' => 'telegram',
            'verification_status' => 'pending',
            'telegram_start_url' => $this->delivery->telegramStartUrl($verification['token']),
        ]], 202);
    }

    public function confirmEmailOtp(ConfirmReminderEmailOtpRequest $request): JsonResponse
    {
        $subscription = $this->currentSubscription($request);
        $verified = $this->subscriptions->verifyEmailOtp((string) $subscription['id'], $request->validated()['otp']);

        if ($verified === null) {
            return response()->json([
                'success' => false,
                'code' => 'otp_invalid_or_expired',
                'message' => 'The verification code is invalid or expired. Request a new code and try again.',
            ], 422);
        }

        return response()->json(['success' => true, 'data' => [
            'channel' => $verified['channel'],
            'verification_status' => $verified['verification_status'],
            'enabled' => $verified['enabled'],
            'timezone' => $verified['timezone'],
            'pending_channel' => $verified['pending_channel'] ?? null,
            'pending_verification_status' => ($verified['pending_channel'] ?? null) === null ? null : 'pending',
        ]]);
    }

    public function changeChannel(ChangeReminderChannelRequest $request): JsonResponse
    {
        $data = $request->validated();

        if ($data['channel'] === 'email' && ! $this->delivery->emailConfigured()) {
            return $this->unavailable('Email delivery is not configured.');
        }

        if ($data['channel'] === 'telegram' && ! $this->delivery->telegramConfigured()) {
            return $this->unavailable('Telegram delivery is not configured.');
        }

        $subscription = $this->currentSubscription($request);
        $token = $this->subscriptions->stageChannelChange((string) $subscription['id'], [
            'channel' => $data['channel'],
            'email' => $data['email'] ?? null,
        ]);

        if ($token === null) {
            return response()->json(['success' => false, 'message' => 'The reminder subscription is unavailable.'], 404);
        }

        try {
            if ($data['channel'] === 'email') {
                $otpChallenge = $this->subscriptions->issueEmailOtp((string) $subscription['id']);

                if ($otpChallenge === null) {
                    return response()->json(['success' => false, 'message' => 'The email verification request is unavailable.'], 409);
                }

                if ($otpChallenge['status'] === 'cooldown') {
                    return $this->emailOtpCooldownResponse($otpChallenge['retry_after']);
                }

                $this->delivery->sendEmailOtp($otpChallenge['email'], $otpChallenge['otp']);

                return response()->json(['success' => true, 'data' => [
                    'pending_channel' => 'email',
                    'verification_status' => 'pending',
                    'otp_expires_in_seconds' => $otpChallenge['expires_in_seconds'],
                ]], 202);
            }

            return response()->json(['success' => true, 'data' => [
                'pending_channel' => 'telegram',
                'verification_status' => 'pending',
                'telegram_start_url' => $this->delivery->telegramStartUrl($token),
            ]], 202);
        } catch (Throwable) {
            return $this->unavailable('The new reminder channel could not be started.');
        }
    }

    public function destroy(Request $request): Response
    {
        if ($this->hasUnexpectedInput($request, [])) {
            return $this->unexpectedInput();
        }

        $subscription = $this->currentSubscription($request);
        $this->subscriptions->delete((string) $subscription['id']);

        return response()->noContent();
    }

    public function showEmailVerification(Request $request): Response
    {
        $token = (string) $request->query('token', '');

        if ($this->hasUnexpectedInput($request, ['token']) || ! preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
            abort(404);
        }

        return response()->view('reminders.email-verification', ['token' => $token]);
    }

    public function confirmEmailVerification(Request $request): Response
    {
        if ($this->hasUnexpectedInput($request, ['token', '_token'])) {
            abort(422);
        }

        $validated = $request->validate(['token' => ['required', 'string', 'size:43', 'regex:/^[A-Za-z0-9_-]+$/']]);

        if ($this->subscriptions->verifyEmailToken($validated['token']) === null) {
            abort(410);
        }

        return response()->view('reminders.email-verification-complete');
    }

    public function showEmailUnsubscribe(Request $request): Response
    {
        $token = (string) $request->query('token', '');

        if ($this->hasUnexpectedInput($request, ['token']) || ! $this->subscriptions->isValidUnsubscribeToken($token)) {
            abort(404);
        }

        return response()->view('reminders.email-unsubscribe', ['token' => $token]);
    }

    public function confirmEmailUnsubscribe(Request $request): Response
    {
        if ($this->hasUnexpectedInput($request, ['token', '_token'])) {
            abort(422);
        }

        $validated = $request->validate(['token' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]+$/']]);

        if (! $this->subscriptions->unsubscribeByToken($validated['token'])) {
            abort(410);
        }

        return response()->view('reminders.email-unsubscribe-complete');
    }

    public function unsubscribeOneClick(Request $request): Response
    {
        $token = (string) $request->query('token', '');

        if ($this->hasUnexpectedInput($request, ['token', 'List-Unsubscribe'])
            || ($request->input('List-Unsubscribe') !== null && $request->input('List-Unsubscribe') !== 'One-Click')) {
            return $this->unexpectedInput();
        }

        if (! $this->subscriptions->unsubscribeByToken($token)) {
            return response()->noContent(404);
        }

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function currentSubscription(Request $request): array
    {
        return $request->attributes->get('reminder_subscription');
    }

    private function unavailable(string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], 503);
    }

    private function emailOtpCooldownResponse(int $retryAfter): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => 'otp_resend_cooldown',
            'message' => 'Please wait before requesting another verification code.',
            'retry_after_seconds' => $retryAfter,
        ], 429, ['Retry-After' => (string) $retryAfter]);
    }

    /** @param list<string> $allowed */
    private function hasUnexpectedInput(Request $request, array $allowed): bool
    {
        return array_diff(array_keys($request->all()), $allowed) !== [];
    }

    private function unexpectedInput(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'The reminder endpoint does not accept those details.',
        ], 422);
    }
}
