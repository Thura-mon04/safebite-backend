<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

class ReminderSubscriptionStore
{
    private const PREFIX = 'safebite:reminders';

    private const SUBSCRIPTIONS_KEY = self::PREFIX.':subscriptions';

    private const DELIVERY_QUEUE_KEY = self::PREFIX.':deliveries';

    private const DEVICE_TOKEN_TTL_SECONDS = 31536000;

    private const VERIFICATION_TOKEN_TTL_SECONDS = 86400;

    private const EMAIL_OTP_TTL_SECONDS = 180;

    private const EMAIL_OTP_RESEND_COOLDOWN_SECONDS = 60;

    private const EMAIL_OTP_MAX_ATTEMPTS = 5;

    private const TELEGRAM_BINDING_TTL_SECONDS = 900;

    /**
     * @param  array{channel: string, email?: string|null, timezone: string}  $attributes
     * @return array{subscription: array<string, mixed>, device_token: string, verification_token: string}
     */
    public function create(array $attributes): array
    {
        $id = (string) Str::ulid();
        $deviceToken = $this->randomToken();
        $verificationToken = $this->randomToken();
        $tokenField = $attributes['channel'] === 'email'
            ? 'email_verification_token_hash'
            : 'telegram_binding_token_hash';
        $tokenTtl = $attributes['channel'] === 'email'
            ? self::VERIFICATION_TOKEN_TTL_SECONDS
            : self::TELEGRAM_BINDING_TTL_SECONDS;
        $tokenKeyType = $attributes['channel'] === 'email'
            ? 'email-verification'
            : 'telegram-binding';
        $record = [
            'id' => $id,
            'token_hash' => hash('sha256', $deviceToken),
            'channel' => $attributes['channel'],
            'email' => '',
            'telegram_chat_id' => '',
            'timezone' => $attributes['timezone'],
            'enabled' => '0',
            'enabled_at' => '',
            'verification_status' => 'pending',
            'last_logged_local_date' => '',
            'last_reminded_local_date' => '',
            $tokenField => hash('sha256', $verificationToken),
        ];

        $this->connection()->transaction(function (\Redis $transaction) use (
            $record,
            $attributes,
            $deviceToken,
            $id,
            $tokenKeyType,
            $tokenTtl,
            $verificationToken,
        ): void {
            $transaction->hMSet($this->subscriptionKey($id), $record);
            $transaction->expire($this->subscriptionKey($id), self::DEVICE_TOKEN_TTL_SECONDS);
            $transaction->set($this->deviceTokenKey($deviceToken), $id, ['ex' => self::DEVICE_TOKEN_TTL_SECONDS]);
            $transaction->set($this->oneTimeTokenKey($tokenKeyType, $verificationToken), $id, ['ex' => $tokenTtl]);

            if ($attributes['channel'] === 'email') {
                $transaction->set($this->pendingEmailKey($id), $attributes['email'], ['ex' => self::VERIFICATION_TOKEN_TTL_SECONDS]);
            }

            $transaction->sAdd(self::SUBSCRIPTIONS_KEY, $id);
        });

        return [
            'subscription' => $this->findById($id) ?? [],
            'device_token' => $deviceToken,
            'verification_token' => $verificationToken,
        ];
    }

    /**
     * @return array{status: 'sent', email: string, otp: string, expires_in_seconds: int}|array{status: 'cooldown', retry_after: int}|null
     */
    public function issueEmailOtp(string $id): ?array
    {
        $subscription = $this->findById($id);

        if ($subscription === null) {
            return null;
        }

        $isPendingEmail = ($subscription['pending_channel'] ?? null) === 'email';
        $isUnverifiedEmail = $subscription['channel'] === 'email' && $subscription['verification_status'] !== 'verified';

        if (! $isPendingEmail && ! $isUnverifiedEmail) {
            return null;
        }

        $email = $this->connection()->get($this->pendingEmailKey($id));

        if (! is_string($email) || $email === '') {
            return null;
        }

        $cooldownKey = $this->emailOtpCooldownKey($id);
        $cooldownSet = $this->connection()->set(
            $cooldownKey,
            '1',
            'EX',
            self::EMAIL_OTP_RESEND_COOLDOWN_SECONDS,
            'NX',
        );

        if (! $cooldownSet) {
            return [
                'status' => 'cooldown',
                'retry_after' => max(1, (int) $this->connection()->ttl($cooldownKey)),
            ];
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->connection()->set(
            $this->emailOtpKey($id),
            $this->emailOtpHash($id, $otp),
            'EX',
            self::EMAIL_OTP_TTL_SECONDS,
        );
        $this->connection()->del($this->emailOtpAttemptsKey($id));

        $this->deleteTokenMapping('email-verification', $subscription['email_verification_token_hash'] ?? null);
        $this->deleteTokenMapping('email-verification', $subscription['pending_email_verification_token_hash'] ?? null);
        $this->connection()->hMSet($this->subscriptionKey($id), [
            'email_verification_token_hash' => '',
            'pending_email_verification_token_hash' => '',
        ]);

        return [
            'status' => 'sent',
            'email' => $email,
            'otp' => $otp,
            'expires_in_seconds' => self::EMAIL_OTP_TTL_SECONDS,
        ];
    }

    /** @return array<string, mixed>|null */
    public function verifyEmailOtp(string $id, string $otp): ?array
    {
        $lock = Cache::store('redis')->lock(self::PREFIX.':verify-email-otp:'.$id, 30);

        if (! $lock->get()) {
            return null;
        }

        try {
            $subscription = $this->findById($id);
            $isPendingEmail = ($subscription['pending_channel'] ?? null) === 'email';
            $isUnverifiedEmail = $subscription !== null
                && $subscription['channel'] === 'email'
                && $subscription['verification_status'] !== 'verified';

            if ($subscription === null || (! $isPendingEmail && ! $isUnverifiedEmail)) {
                return null;
            }

            $email = $this->connection()->get($this->pendingEmailKey($id));
            $otpHash = $this->connection()->get($this->emailOtpKey($id));

            if (! is_string($email) || $email === '' || ! is_string($otpHash)) {
                return null;
            }

            $attemptKey = $this->emailOtpAttemptsKey($id);
            $attempts = (int) $this->connection()->incr($attemptKey);

            if ($attempts === 1) {
                $this->connection()->expire($attemptKey, self::EMAIL_OTP_TTL_SECONDS);
            }

            if ($attempts > self::EMAIL_OTP_MAX_ATTEMPTS) {
                $this->connection()->del($this->emailOtpKey($id), $attemptKey);

                return null;
            }

            if (! hash_equals($otpHash, $this->emailOtpHash($id, $otp))) {
                if ($attempts === self::EMAIL_OTP_MAX_ATTEMPTS) {
                    $this->connection()->del($this->emailOtpKey($id));
                }

                return null;
            }

            $this->connection()->del($this->emailOtpKey($id), $attemptKey);

            if ($isPendingEmail) {
                if (! $this->promotePendingChannel($subscription, null)) {
                    return null;
                }
            } else {
                $this->connection()->hMSet($this->subscriptionKey($id), [
                    'email' => $email,
                    'verification_status' => 'verified',
                    'email_verification_token_hash' => '',
                ]);
                $this->connection()->del($this->pendingEmailKey($id));

                $unsubscribeToken = $this->unsubscribeToken($id);
                $this->connection()->hSet($this->subscriptionKey($id), 'unsubscribe_token_hash', hash('sha256', $unsubscribeToken));
                $this->connection()->set($this->oneTimeTokenKey('email-unsubscribe', $unsubscribeToken), $id, 'EX', self::DEVICE_TOKEN_TTL_SECONDS);
            }

            return $this->findById($id);
        } finally {
            $lock->release();
        }
    }

    /** @return array<string, mixed>|null */
    public function findByDeviceToken(string $token): ?array
    {
        $id = $this->connection()->get($this->deviceTokenKey($token));

        return is_string($id) ? $this->findById($id) : null;
    }

    /** @return array<string, mixed>|null */
    public function findById(string $id): ?array
    {
        $record = $this->connection()->hGetAll($this->subscriptionKey($id));

        if (! is_array($record) || $record === []) {
            return null;
        }

        foreach ([
            'email',
            'telegram_chat_id',
            'enabled_at',
            'last_logged_local_date',
            'last_reminded_local_date',
            'pending_channel',
        ] as $field) {
            if (($record[$field] ?? '') === '') {
                $record[$field] = null;
            }
        }

        $record['enabled'] = ($record['enabled'] ?? '0') === '1';

        return $record;
    }

    /** @return array<string, mixed>|null */
    public function verifyEmailToken(string $token): ?array
    {
        $lock = Cache::store('redis')->lock(self::PREFIX.':consume-email:'.hash('sha256', $token), 30);

        if (! $lock->get()) {
            return null;
        }

        try {
            return $this->verifyEmailTokenWhileLocked($token);
        } finally {
            $lock->release();
        }
    }

    /** @return array<string, mixed>|null */
    private function verifyEmailTokenWhileLocked(string $token): ?array
    {
        $id = $this->connection()->get($this->oneTimeTokenKey('email-verification', $token));

        if (! is_string($id)) {
            return null;
        }

        $subscription = $this->findById($id);

        if ($subscription === null) {
            return null;
        }

        $tokenHash = hash('sha256', $token);
        $isInitialAddress = ($subscription['email_verification_token_hash'] ?? null) === $tokenHash;
        $isPendingAddress = ($subscription['pending_email_verification_token_hash'] ?? null) === $tokenHash;

        if (! $isInitialAddress && ! $isPendingAddress) {
            return null;
        }

        if ($isPendingAddress) {
            if (! $this->promotePendingChannel($subscription, null)) {
                return null;
            }

            $subscription = $this->findById($id);

            if ($subscription === null) {
                return null;
            }
        } else {
            $email = $this->connection()->get($this->pendingEmailKey($id));

            if (! is_string($email) || $email === '') {
                return null;
            }

            $this->connection()->hMSet($this->subscriptionKey($id), [
                'email' => $email,
                'verification_status' => 'verified',
                'email_verification_token_hash' => '',
            ]);
            $this->connection()->del($this->pendingEmailKey($id));
        }

        $this->connection()->del($this->oneTimeTokenKey('email-verification', $token));
        $unsubscribeToken = $this->unsubscribeToken($id);
        $this->connection()->hSet($this->subscriptionKey($id), 'unsubscribe_token_hash', hash('sha256', $unsubscribeToken));
        $this->connection()->set($this->oneTimeTokenKey('email-unsubscribe', $unsubscribeToken), $id, 'EX', self::DEVICE_TOKEN_TTL_SECONDS);

        return $this->findById($id);
    }

    /**
     * @return array{token: string, channel: string, email: string|null}|null
     */
    public function refreshVerification(string $id): ?array
    {
        $subscription = $this->findById($id);

        if ($subscription === null || $subscription['verification_status'] === 'verified') {
            return null;
        }

        $channel = $subscription['pending_channel'] ?? $subscription['channel'];
        $email = $channel === 'email'
            ? $this->connection()->get($this->pendingEmailKey($id))
            : null;

        if ($channel === 'email' && (! is_string($email) || $email === '')) {
            return null;
        }

        $token = $this->randomToken();
        $tokenType = $channel === 'email' ? 'email-verification' : 'telegram-binding';
        $tokenTtl = $channel === 'email' ? self::VERIFICATION_TOKEN_TTL_SECONDS : self::TELEGRAM_BINDING_TTL_SECONDS;
        $tokenField = ($subscription['pending_channel'] ?? null) !== null
            ? ($channel === 'email' ? 'pending_email_verification_token_hash' : 'pending_telegram_binding_token_hash')
            : ($channel === 'email' ? 'email_verification_token_hash' : 'telegram_binding_token_hash');

        $this->connection()->hSet($this->subscriptionKey($id), $tokenField, hash('sha256', $token));
        $this->connection()->set($this->oneTimeTokenKey($tokenType, $token), $id, 'EX', $tokenTtl);

        return ['token' => $token, 'channel' => $channel, 'email' => $email];
    }

    /**
     * @param  array{channel: string, email?: string|null}  $attributes
     */
    public function stageChannelChange(string $id, array $attributes): ?string
    {
        $subscription = $this->findById($id);

        if ($subscription === null) {
            return null;
        }

        $this->clearEmailOtp($id);

        $this->deleteTokenMapping('email-verification', $subscription['pending_email_verification_token_hash'] ?? null);
        $this->deleteTokenMapping('telegram-binding', $subscription['pending_telegram_binding_token_hash'] ?? null);
        $this->deleteTokenMapping('email-verification', $subscription['email_verification_token_hash'] ?? null);
        $this->deleteTokenMapping('telegram-binding', $subscription['telegram_binding_token_hash'] ?? null);

        $token = $this->randomToken();
        $tokenType = $attributes['channel'] === 'email' ? 'email-verification' : 'telegram-binding';
        $tokenField = $attributes['channel'] === 'email'
            ? 'pending_email_verification_token_hash'
            : 'pending_telegram_binding_token_hash';
        $ttl = $attributes['channel'] === 'email'
            ? self::VERIFICATION_TOKEN_TTL_SECONDS
            : self::TELEGRAM_BINDING_TTL_SECONDS;

        $this->connection()->hMSet($this->subscriptionKey($id), [
            'pending_channel' => $attributes['channel'],
            'pending_email_verification_token_hash' => '',
            'pending_telegram_binding_token_hash' => '',
            'email_verification_token_hash' => '',
            'telegram_binding_token_hash' => '',
            $tokenField => hash('sha256', $token),
        ]);

        if ($attributes['channel'] === 'email') {
            $this->connection()->set($this->pendingEmailKey($id), $attributes['email'], 'EX', $ttl);
        } else {
            $this->connection()->del($this->pendingEmailKey($id));
        }

        $this->connection()->set($this->oneTimeTokenKey($tokenType, $token), $id, 'EX', $ttl);

        return $token;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function completeTelegramBinding(string $token, string $chatId): ?array
    {
        $lock = Cache::store('redis')->lock(self::PREFIX.':consume-telegram:'.hash('sha256', $token), 30);

        if (! $lock->get()) {
            return null;
        }

        try {
            return $this->completeTelegramBindingWhileLocked($token, $chatId);
        } finally {
            $lock->release();
        }
    }

    /** @return array<string, mixed>|null */
    private function completeTelegramBindingWhileLocked(string $token, string $chatId): ?array
    {
        $id = $this->connection()->get($this->oneTimeTokenKey('telegram-binding', $token));

        if (! is_string($id)) {
            return null;
        }

        $subscription = $this->findById($id);

        if ($subscription === null) {
            return null;
        }

        $tokenHash = hash('sha256', $token);
        $isInitialBinding = ($subscription['telegram_binding_token_hash'] ?? null) === $tokenHash;
        $isPendingBinding = ($subscription['pending_telegram_binding_token_hash'] ?? null) === $tokenHash;

        if (! $isInitialBinding && ! $isPendingBinding) {
            return null;
        }

        $chatKey = $this->telegramChatKey($chatId);
        $this->connection()->sAdd($chatKey, $id);

        if ($isPendingBinding) {
            $this->promotePendingChannel($subscription, $chatId);
        } else {
            $this->connection()->hMSet($this->subscriptionKey($id), [
                'telegram_chat_id' => $chatId,
                'telegram_binding_token_hash' => '',
                'verification_status' => 'verified',
            ]);
        }

        $this->connection()->del($this->oneTimeTokenKey('telegram-binding', $token));

        return $this->findById($id);
    }

    /** @return list<string> */
    public function disconnectTelegramChat(string $chatId): array
    {
        $chatKey = $this->telegramChatKey($chatId);
        $ids = $this->connection()->sMembers($chatKey);
        $disconnected = [];

        foreach ($ids as $id) {
            $subscription = $this->findById((string) $id);

            if ($subscription === null || ($subscription['telegram_chat_id'] ?? null) !== $chatId) {
                continue;
            }

            $this->connection()->hMSet($this->subscriptionKey((string) $id), [
                'telegram_chat_id' => '',
                'enabled' => '0',
                'verification_status' => 'pending',
            ]);
            $disconnected[] = (string) $id;
        }

        $this->connection()->del($chatKey);

        return $disconnected;
    }

    /** @param array{timezone?: string, enabled?: bool} $changes */
    public function update(string $id, array $changes): ?array
    {
        $subscription = $this->findById($id);

        if ($subscription === null) {
            return null;
        }

        $stored = [];

        if (array_key_exists('timezone', $changes)) {
            $stored['timezone'] = $changes['timezone'];
        }

        if (array_key_exists('enabled', $changes)) {
            if ($changes['enabled'] && $subscription['verification_status'] !== 'verified') {
                return null;
            }

            $stored['enabled'] = $changes['enabled'] ? '1' : '0';

            if ($changes['enabled'] && ! $subscription['enabled']) {
                $stored['enabled_at'] = CarbonImmutable::now('UTC')->toIso8601String();
            }
        }

        if ($stored !== []) {
            $this->connection()->hMSet($this->subscriptionKey($id), $stored);
        }

        return $this->findById($id);
    }

    public function logIntake(string $id): ?array
    {
        $subscription = $this->findById($id);

        if ($subscription === null) {
            return null;
        }

        $localDate = CarbonImmutable::now($subscription['timezone'])->toDateString();
        $this->connection()->hSet($this->subscriptionKey($id), 'last_logged_local_date', $localDate);

        return $this->findById($id);
    }

    /** @return list<string> */
    public function subscriptionIds(): array
    {
        return array_map('strval', $this->connection()->sMembers(self::SUBSCRIPTIONS_KEY));
    }

    public function removeExpiredSubscriptionId(string $id): void
    {
        $this->connection()->sRem(self::SUBSCRIPTIONS_KEY, $id);
    }

    public function delete(string $id): void
    {
        $subscription = $this->findById($id);

        if ($subscription === null) {
            return;
        }

        $this->connection()->del($this->deviceTokenKeyFromHash($subscription['token_hash']));
        $this->deleteTokenMapping('email-verification', $subscription['email_verification_token_hash'] ?? null);
        $this->deleteTokenMapping('telegram-binding', $subscription['telegram_binding_token_hash'] ?? null);
        $this->deleteTokenMapping('email-verification', $subscription['pending_email_verification_token_hash'] ?? null);
        $this->deleteTokenMapping('telegram-binding', $subscription['pending_telegram_binding_token_hash'] ?? null);
        $this->deleteTokenMapping('email-unsubscribe', $subscription['unsubscribe_token_hash'] ?? null);
        $this->connection()->del($this->pendingEmailKey($id));
        $this->clearEmailOtp($id);
        $deliveryEventKeys = $this->connection()->sMembers($this->deliveryEventsKey($id));

        foreach ($deliveryEventKeys as $eventKey) {
            $this->connection()->del((string) $eventKey);
            $this->connection()->zRem(self::DELIVERY_QUEUE_KEY, (string) $eventKey);
        }

        $this->connection()->del($this->deliveryEventsKey($id));

        if (($subscription['telegram_chat_id'] ?? null) !== null) {
            $this->connection()->sRem($this->telegramChatKey($subscription['telegram_chat_id']), $id);
        }

        $this->connection()->del($this->subscriptionKey($id));
        $this->connection()->sRem(self::SUBSCRIPTIONS_KEY, $id);
    }

    public function unsubscribeByToken(string $token): bool
    {
        $lock = Cache::store('redis')->lock(self::PREFIX.':consume-unsubscribe:'.hash('sha256', $token), 30);

        if (! $lock->get()) {
            return false;
        }

        try {
            return $this->unsubscribeByTokenWhileLocked($token);
        } finally {
            $lock->release();
        }
    }

    private function unsubscribeByTokenWhileLocked(string $token): bool
    {
        $id = $this->connection()->get($this->oneTimeTokenKey('email-unsubscribe', $token));

        if (! is_string($id)) {
            return false;
        }

        $subscription = $this->findById($id);

        if ($subscription === null || ! hash_equals((string) ($subscription['unsubscribe_token_hash'] ?? ''), hash('sha256', $token))) {
            return false;
        }

        $this->connection()->hMSet($this->subscriptionKey($id), [
            'email' => '',
            'enabled' => '0',
            'verification_status' => 'pending',
            'unsubscribe_token_hash' => '',
        ]);
        $this->connection()->del($this->oneTimeTokenKey('email-unsubscribe', $token));

        return true;
    }

    public function isValidUnsubscribeToken(string $token): bool
    {
        $id = $this->connection()->get($this->oneTimeTokenKey('email-unsubscribe', $token));
        $subscription = is_string($id) ? $this->findById($id) : null;

        return $subscription !== null
            && hash_equals((string) ($subscription['unsubscribe_token_hash'] ?? ''), hash('sha256', $token));
    }

    public function unsubscribeToken(string $id): string
    {
        return hash_hmac('sha256', 'safebite-reminder-unsubscribe:'.$id, (string) config('app.key'));
    }

    public function queueReminder(string $id, string $localDate, int $dueAt): void
    {
        $eventKey = $this->deliveryKey($id, $localDate);
        $event = [
            'subscription_id' => $id,
            'local_date' => $localDate,
            'attempts' => 0,
            'status' => 'pending',
        ];
        $connection = $this->connection();

        $connection->transaction(function (\Redis $transaction) use ($dueAt, $event, $eventKey, $id, $localDate): void {
            $transaction->set($eventKey, json_encode($event, JSON_THROW_ON_ERROR), ['nx', 'ex' => 2592000]);
            $transaction->hSet($this->subscriptionKey($id), 'last_reminded_local_date', $localDate);
            $transaction->zAdd(self::DELIVERY_QUEUE_KEY, $dueAt, $eventKey);
            $transaction->sAdd($this->deliveryEventsKey($id), $eventKey);
            $transaction->expire($this->deliveryEventsKey($id), self::DEVICE_TOKEN_TTL_SECONDS);
        });
    }

    /** @return list<string> */
    public function dueDeliveryKeys(int $timestamp): array
    {
        return array_map('strval', $this->connection()->zRangeByScore(self::DELIVERY_QUEUE_KEY, '-inf', (string) $timestamp));
    }

    /** @return array<string, mixed>|null */
    public function claimDelivery(string $eventKey): ?array
    {
        $connection = $this->connection();
        $event = $this->delivery($eventKey);

        if ($event === null || $event['status'] !== 'pending') {
            $connection->zRem(self::DELIVERY_QUEUE_KEY, $eventKey);

            return null;
        }

        $event['status'] = 'sending';
        $event['attempts'] = (int) $event['attempts'] + 1;
        $connection->transaction(function (\Redis $transaction) use ($event, $eventKey): void {
            $transaction->set($eventKey, json_encode($event, JSON_THROW_ON_ERROR), ['ex' => 2592000]);
            $transaction->zRem(self::DELIVERY_QUEUE_KEY, $eventKey);
        });

        return $event;
    }

    /** @param array{subscription_id: string, local_date: string, attempts: int, status: string} $event */
    public function finishDelivery(string $eventKey, array $event): void
    {
        $this->connection()->transaction(function (\Redis $transaction) use ($event, $eventKey): void {
            $transaction->del($eventKey);
            $transaction->zRem(self::DELIVERY_QUEUE_KEY, $eventKey);
            $transaction->sRem($this->deliveryEventsKey((string) $event['subscription_id']), $eventKey);
        });
    }

    /** @param array{subscription_id: string, local_date: string, attempts: int, status: string} $event */
    public function retryDelivery(string $eventKey, array $event, int $retryAt): void
    {
        $event['status'] = 'pending';
        $this->connection()->transaction(function (\Redis $transaction) use ($event, $eventKey, $retryAt): void {
            $transaction->set($eventKey, json_encode($event, JSON_THROW_ON_ERROR), ['ex' => 2592000]);
            $transaction->zAdd(self::DELIVERY_QUEUE_KEY, $retryAt, $eventKey);
        });
    }

    /** @return array<string, mixed>|null */
    private function delivery(string $eventKey): ?array
    {
        $json = $this->connection()->get($eventKey);
        $event = is_string($json) ? json_decode($json, true) : null;

        return is_array($event) ? $event : null;
    }

    /** @param array<string, mixed> $subscription */
    private function promotePendingChannel(array $subscription, ?string $chatId): bool
    {
        $id = (string) $subscription['id'];
        $oldChatId = $subscription['telegram_chat_id'] ?? null;
        $channel = (string) $subscription['pending_channel'];
        $pendingEmail = $channel === 'email' ? $this->connection()->get($this->pendingEmailKey($id)) : '';

        if ($channel === 'email' && (! is_string($pendingEmail) || $pendingEmail === '')) {
            return false;
        }

        $email = $channel === 'email' ? $pendingEmail : '';

        if ($oldChatId !== null) {
            $this->connection()->sRem($this->telegramChatKey($oldChatId), $id);
        }

        $fields = [
            'channel' => $channel,
            'email' => $email,
            'telegram_chat_id' => $chatId ?? '',
            'verification_status' => 'verified',
            'pending_channel' => '',
            'pending_email_verification_token_hash' => '',
            'pending_telegram_binding_token_hash' => '',
        ];

        $this->connection()->hMSet($this->subscriptionKey($id), $fields);
        $this->connection()->del($this->pendingEmailKey($id));
        $this->clearEmailOtp($id);
        $this->deleteTokenMapping('email-verification', $subscription['pending_email_verification_token_hash'] ?? null);
        $this->deleteTokenMapping('telegram-binding', $subscription['pending_telegram_binding_token_hash'] ?? null);
        $this->deleteTokenMapping('email-unsubscribe', $subscription['unsubscribe_token_hash'] ?? null);

        if ($channel === 'email') {
            $unsubscribeToken = $this->unsubscribeToken($id);
            $this->connection()->hSet($this->subscriptionKey($id), 'unsubscribe_token_hash', hash('sha256', $unsubscribeToken));
            $this->connection()->set($this->oneTimeTokenKey('email-unsubscribe', $unsubscribeToken), $id, 'EX', self::DEVICE_TOKEN_TTL_SECONDS);
        } else {
            $this->connection()->hSet($this->subscriptionKey($id), 'unsubscribe_token_hash', '');
        }

        return true;
    }

    private function randomToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private function connection(): Connection
    {
        return Redis::connection('default');
    }

    private function subscriptionKey(string $id): string
    {
        return self::PREFIX.':subscription:'.$id;
    }

    private function deviceTokenKey(string $token): string
    {
        return $this->deviceTokenKeyFromHash(hash('sha256', $token));
    }

    private function deviceTokenKeyFromHash(string $hash): string
    {
        return self::PREFIX.':device-token:'.$hash;
    }

    private function oneTimeTokenKey(string $type, string $token): string
    {
        return self::PREFIX.':'.$type.':'.hash('sha256', $token);
    }

    private function telegramChatKey(string $chatId): string
    {
        return self::PREFIX.':telegram-chat:'.hash('sha256', $chatId);
    }

    private function deliveryKey(string $id, string $localDate): string
    {
        return self::PREFIX.':delivery:'.$id.':'.$localDate;
    }

    private function deliveryEventsKey(string $id): string
    {
        return self::PREFIX.':delivery-events:'.$id;
    }

    private function pendingEmailKey(string $id): string
    {
        return self::PREFIX.':pending-email:'.$id;
    }

    private function emailOtpKey(string $id): string
    {
        return self::PREFIX.':email-otp:'.$id;
    }

    private function emailOtpAttemptsKey(string $id): string
    {
        return self::PREFIX.':email-otp-attempts:'.$id;
    }

    private function emailOtpCooldownKey(string $id): string
    {
        return self::PREFIX.':email-otp-cooldown:'.$id;
    }

    private function emailOtpHash(string $id, string $otp): string
    {
        return hash_hmac('sha256', $id.':'.$otp, (string) config('app.key'));
    }

    private function clearEmailOtp(string $id): void
    {
        $this->connection()->del($this->emailOtpKey($id));
        $this->connection()->del($this->emailOtpAttemptsKey($id));
        $this->connection()->del($this->emailOtpCooldownKey($id));
    }

    private function deleteTokenMapping(string $type, ?string $hash): void
    {
        if ($hash === null || $hash === '') {
            return;
        }

        $this->connection()->del(self::PREFIX.':'.$type.':'.$hash);
    }
}
