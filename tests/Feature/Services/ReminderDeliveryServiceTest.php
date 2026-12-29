<?php

namespace Tests\Feature\Services;

use App\Services\ReminderDeliveryService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReminderDeliveryServiceTest extends TestCase
{
    public function test_telegram_reminder_sends_a_friendly_burmese_message(): void
    {
        config(['services.telegram.bot_token' => 'test-token', 'app.website_url' => 'https://safebite-vision.vercel.app/']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true])]);

        app(ReminderDeliveryService::class)->sendReminder([
            'channel' => 'telegram',
            'telegram_chat_id' => '123',
        ], '');

        Http::assertSent(fn (Request $request): bool => $request['chat_id'] === '123'
            && $request['text'] === "ဒီနေ့ စားသောက်ခဲ့တာလေးတွေ မှတ်တမ်းမတင်ရသေးဘူးနော်။ အချိန်ရတဲ့အခါ SafeBite ဝဘ်ဆိုဒ်ကို ဖွင့်ပြီး မှတ်တမ်းတင်ထားလိုက်ပါ 😊\n\nhttps://safebite-vision.vercel.app/");
    }
}
