<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FeedbackTest extends TestCase
{
    private const TELEGRAM_URL = 'https://api.telegram.org/botfeedback-token/sendMessage';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.telegram.bot_token' => 'reminder-token',
            'services.telegram.feedback_bot_token' => 'feedback-token',
            'services.telegram.feedback_chat_id' => '-100123',
        ]);
        Http::preventStrayRequests();
    }

    public function test_feedback_is_sent_to_the_configured_telegram_group(): void
    {
        Http::fake([self::TELEGRAM_URL => Http::response(['ok' => true])]);

        $this->postJson('/api/feedback', [
            'name' => 'Aye Aye',
            'email' => 'aye@example.com',
            'message' => 'The scanner is helpful.',
            'chat_id' => 'another-chat',
        ])->assertOk()->assertJsonPath('success', true);

        Http::assertSent(fn (Request $request): bool => $request->url() === self::TELEGRAM_URL
            && $request['chat_id'] === '-100123'
            && $request['text'] === "New SafeBite feedback\n\nName: Aye Aye\n\nEmail: aye@example.com\n\nMessage:\nThe scanner is helpful.");
    }

    public function test_feedback_can_be_submitted_without_contact_details(): void
    {
        Http::fake([self::TELEGRAM_URL => Http::response(['ok' => true])]);

        $this->postJson('/api/feedback', ['message' => 'Thank you'])->assertOk();

        Http::assertSent(fn (Request $request): bool => $request['text'] === "New SafeBite feedback\n\nMessage:\nThank you");
    }

    public function test_invalid_feedback_is_not_sent(): void
    {
        Http::fake([self::TELEGRAM_URL => Http::response(['ok' => true])]);

        $this->postJson('/api/feedback', ['message' => str_repeat('a', 3001), 'name' => str_repeat('a', 101), 'email' => 'invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors(['message', 'name', 'email']);
        $this->postJson('/api/feedback', [])->assertUnprocessable()->assertJsonValidationErrors(['message']);

        Http::assertNothingSent();
    }

    public function test_feedback_is_unavailable_when_telegram_is_not_configured(): void
    {
        Http::fake([self::TELEGRAM_URL => Http::response(['ok' => true])]);
        config(['services.telegram.feedback_chat_id' => null]);

        $this->postJson('/api/feedback', ['message' => 'Hello'])->assertStatus(503)->assertJsonPath('success', false);

        Http::assertNothingSent();
    }

    public function test_feedback_does_not_use_the_reminder_token_when_its_own_token_is_missing(): void
    {
        Http::fake([self::TELEGRAM_URL => Http::response(['ok' => true])]);
        config(['services.telegram.feedback_bot_token' => null]);

        $this->postJson('/api/feedback', ['message' => 'Hello'])->assertStatus(503)->assertJsonPath('success', false);

        Http::assertNothingSent();
    }

    public function test_telegram_rejection_is_reported_as_delivery_failure(): void
    {
        Http::fake([self::TELEGRAM_URL => Http::response(['ok' => false, 'description' => 'private error'], 400)]);

        $this->postJson('/api/feedback', ['message' => 'Hello'])
            ->assertStatus(502)->assertJsonPath('success', false)->assertDontSee('private error');

        Http::assertSentCount(1);
    }

    public function test_connection_failure_is_reported_as_delivery_failure(): void
    {
        Http::fake([self::TELEGRAM_URL => Http::failedConnection()]);

        $this->postJson('/api/feedback', ['message' => 'Hello'])->assertStatus(502)->assertJsonPath('success', false);

        Http::assertSentCount(1);
    }

    public function test_feedback_submissions_are_rate_limited(): void
    {
        Http::fake([self::TELEGRAM_URL => Http::response(['ok' => true])]);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/feedback', ['message' => 'Hello'])->assertOk();
        }

        $this->postJson('/api/feedback', ['message' => 'Hello'])->assertStatus(429);
        Http::assertSentCount(5);
    }
}
