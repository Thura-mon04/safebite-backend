<?php

namespace Tests\Feature;

use App\Mail\ReminderNotification;
use App\Services\ReminderSubscriptionStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ReminderRunnerTest extends TestCase
{
    public function test_due_email_is_sent_once_with_fake_mail(): void
    {
        $socket = getenv('REMINDER_TEST_REDIS_SOCKET');
        if (! is_string($socket) || $socket === '' || ! extension_loaded('redis')) {
            $this->markTestSkipped('Set REMINDER_TEST_REDIS_SOCKET to an isolated Redis server socket.');
        }
        $connection = ['host' => $socket, 'port' => 0, 'database' => 0, 'password' => null, 'username' => null, 'url' => null];
        config([
            'database.redis.client' => 'phpredis',
            'database.redis.options.prefix' => 'runner-test-'.bin2hex(random_bytes(8)).':',
            'database.redis.default' => $connection,
            'database.redis.cache' => $connection,
            'mail.default' => 'smtp',
            'mail.from.address' => 'sender@example.com',
        ]);
        Mail::fake();
        try {
            CarbonImmutable::setTestNow('2026-01-01 09:00:00 UTC');
            $store = app(ReminderSubscriptionStore::class);
            $created = $store->create(['channel' => 'email', 'email' => 'test@example.com', 'timezone' => 'UTC']);
            $id = $created['subscription']['id'];
            $verified = $store->verifyEmailToken($created['verification_token']);
            $this->assertSame('verified', $verified['verification_status']);
            $store->update($id, ['enabled' => true]);
            CarbonImmutable::setTestNow('2026-01-01 13:00:00 UTC');
            $this->artisan('reminders:run')->assertSuccessful();
            $this->artisan('reminders:run')->assertSuccessful();
            Mail::assertSent(ReminderNotification::class, 1);
            $this->assertSame('2026-01-01', $store->findById($id)['last_reminded_local_date']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }
}
