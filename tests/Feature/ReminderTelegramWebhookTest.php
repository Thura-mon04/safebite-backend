<?php

namespace Tests\Feature;

use App\Http\Middleware\ThrottleReminderRequests;
use App\Services\ReminderSubscriptionStore;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\TestCase;

class ReminderTelegramWebhookTest extends TestCase
{
    private const START_MESSAGE = 'System အသုံးပြုခြင်းအတွက် ကျေးဇူးတင်ပါတယ်ခင်ဗျာ။ လူကြီးမင်းရဲ့ Calorie Goal ပြည့်မီဖို့အတွက် ကျွန်တော်တို့ဘက်က အစွမ်းကုန် remind လုပ်ပေးပါမယ်ခင်ဗျ။ 😇😇😇';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.telegram.bot_token' => 'test-token', 'services.telegram.webhook_secret' => 'test-secret']);
        $this->withoutMiddleware(ThrottleReminderRequests::class);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true])]);
    }

    public function test_plain_start_receives_welcome_and_connection_instructions(): void
    {
        $this->postJson('/api/reminders/telegram/webhook', [
            'message' => ['chat' => ['id' => 123, 'type' => 'private'], 'text' => '/start'],
        ], ['X-Telegram-Bot-Api-Secret-Token' => 'test-secret'])->assertOk();

        Http::assertSent(fn (Request $request): bool => $request['chat_id'] === '123'
            && str_starts_with($request['text'], self::START_MESSAGE)
            && str_contains($request['text'], 'SafeBite ဝဘ်ဆိုဒ်ရှိ reminder settings'));
    }

    public function test_valid_start_link_connects_the_subscription_and_sends_welcome(): void
    {
        $token = str_repeat('a', 43);
        $this->mock(ReminderSubscriptionStore::class, function (MockInterface $mock) use ($token): void {
            $mock->shouldReceive('completeTelegramBinding')->once()->with($token, '123')->andReturn(['id' => 'subscription']);
        });

        $this->postJson('/api/reminders/telegram/webhook', [
            'message' => ['chat' => ['id' => 123, 'type' => 'private'], 'text' => '/start '.$token],
        ], ['X-Telegram-Bot-Api-Secret-Token' => 'test-secret'])->assertOk();

        Http::assertSent(fn (Request $request): bool => $request['chat_id'] === '123'
            && str_starts_with($request['text'], self::START_MESSAGE)
            && str_contains($request['text'], 'Telegram ချိတ်ဆက်ပြီးပါပြီ။'));
    }

    public function test_invalid_start_link_does_not_report_a_successful_connection(): void
    {
        $token = str_repeat('b', 43);
        $this->mock(ReminderSubscriptionStore::class, function (MockInterface $mock) use ($token): void {
            $mock->shouldReceive('completeTelegramBinding')->once()->with($token, '123')->andReturnNull();
        });

        $this->postJson('/api/reminders/telegram/webhook', [
            'message' => ['chat' => ['id' => 123, 'type' => 'private'], 'text' => '/start '.$token],
        ], ['X-Telegram-Bot-Api-Secret-Token' => 'test-secret'])->assertOk();

        Http::assertSent(fn (Request $request): bool => str_contains($request['text'], 'invalid or expired'));
    }

    public function test_start_with_invalid_webhook_secret_is_rejected(): void
    {
        $this->postJson('/api/reminders/telegram/webhook', [
            'message' => ['chat' => ['id' => 123, 'type' => 'private'], 'text' => '/start'],
        ], ['X-Telegram-Bot-Api-Secret-Token' => 'wrong-secret'])->assertForbidden();

        Http::assertNothingSent();
    }
}
