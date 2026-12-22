<?php

namespace Tests\Feature;

use App\Mail\ReminderEmailOtp;
use App\Services\ReminderSubscriptionStore;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ReminderSubscriptionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $socket = getenv('REMINDER_TEST_REDIS_SOCKET');

        if (! is_string($socket) || $socket === '' || ! extension_loaded('redis')) {
            $this->markTestSkipped('Set REMINDER_TEST_REDIS_SOCKET to an isolated Redis server socket.');
        }

        $connection = ['host' => $socket, 'port' => 0, 'database' => 0, 'password' => null, 'username' => null, 'url' => null];
        config([
            'database.redis.client' => 'phpredis',
            'database.redis.options.prefix' => 'reminder-test-'.bin2hex(random_bytes(8)).':',
            'database.redis.default' => $connection,
            'database.redis.cache' => $connection,
            'mail.default' => 'smtp',
            'mail.from.address' => 'test@example.com',
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.bot_username' => 'test_bot',
            'services.telegram.webhook_secret' => 'test-secret',
        ]);
    }

    public function test_email_subscription_is_created_and_verification_code_is_sent(): void
    {
        Mail::fake();

        $response = $this->postJson('/api/reminders/subscriptions', [
            'channel' => 'email',
            'email' => 'test@example.com',
            'timezone' => 'UTC',
        ]);

        $response->assertCreated()->assertJsonPath('data.channel', 'email')->assertJsonPath('data.verification_status', 'pending');
        $subscription = app(ReminderSubscriptionStore::class)->findByDeviceToken($response->json('data.device_token'));
        $this->assertSame($response->json('data.subscription_id'), $subscription['id']);
        Mail::assertSent(ReminderEmailOtp::class, fn (ReminderEmailOtp $mail): bool => $mail->hasTo('test@example.com'));
    }

    public function test_telegram_subscription_and_reminder_delivery_queue_are_persisted(): void
    {
        $response = $this->postJson('/api/reminders/subscriptions', ['channel' => 'telegram', 'timezone' => 'UTC']);

        $response->assertCreated()->assertJsonPath('data.channel', 'telegram')->assertJsonPath('data.verification_status', 'pending');
        $store = app(ReminderSubscriptionStore::class);
        $id = $response->json('data.subscription_id');
        $this->assertSame($id, $store->findByDeviceToken($response->json('data.device_token'))['id']);

        $store->queueReminder($id, '2026-01-01', 1000);
        $keys = $store->dueDeliveryKeys(1000);
        $this->assertCount(1, $keys);
        $event = $store->claimDelivery($keys[0]);
        $this->assertSame('sending', $event['status']);
        $store->retryDelivery($keys[0], $event, 2000);
        $this->assertSame($keys, $store->dueDeliveryKeys(2000));
        $retriedEvent = $store->claimDelivery($keys[0]);
        $this->assertSame(2, $retriedEvent['attempts']);
        $store->finishDelivery($keys[0], $retriedEvent);
        $this->assertSame([], $store->dueDeliveryKeys(2000));
    }
}
