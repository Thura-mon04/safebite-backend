<?php

namespace App\Http\Controllers;

use App\Services\ReminderDeliveryService;
use App\Services\ReminderSubscriptionStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ReminderTelegramWebhookController extends Controller
{
    private const START_MESSAGE = 'System အသုံးပြုခြင်းအတွက် ကျေးဇူးတင်ပါတယ်ခင်ဗျာ။ လူကြီးမင်းရဲ့ Calorie Goal ပြည့်မီဖို့အတွက် ကျွန်တော်တို့ဘက်က အစွမ်းကုန် remind လုပ်ပေးပါမယ်ခင်ဗျ။ 😇😇😇';

    public function __construct(
        private readonly ReminderSubscriptionStore $subscriptions,
        private readonly ReminderDeliveryService $delivery,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $expectedSecret = (string) config('services.telegram.webhook_secret');
        $receivedSecret = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');

        if ($expectedSecret === '' || ! hash_equals($expectedSecret, $receivedSecret)) {
            return response()->json(['ok' => false], 403);
        }

        $message = $request->input('message');
        $chatId = data_get($message, 'chat.id');
        $chatType = data_get($message, 'chat.type');
        $text = data_get($message, 'text');

        if (! is_array($message)
            || (! is_int($chatId) && ! is_string($chatId))
            || $chatType !== 'private'
            || ! is_string($text)) {
            return response()->json(['ok' => true]);
        }

        $chatId = (string) $chatId;

        if (preg_match('/^\/start(?:@[A-Za-z0-9_]+)?$/', trim($text)) === 1) {
            $this->replySafely($chatId, self::START_MESSAGE."\n\nသတိပေးချက်ရယူရန် အက်ပ်၏ reminder settings မှ Telegram ကို ချိတ်ဆက်ပြီး ဖွင့်ပါ။");

            return response()->json(['ok' => true]);
        }

        if (preg_match('/^\/start(?:@[A-Za-z0-9_]+)?\s+([A-Za-z0-9_-]{43})$/', trim($text), $matches) === 1) {
            $subscription = $this->subscriptions->completeTelegramBinding($matches[1], $chatId);

            if ($subscription !== null) {
                $reply = self::START_MESSAGE."\n\nTelegram ချိတ်ဆက်ပြီးပါပြီ။ သတိပေးချက်ရယူရန် အက်ပ်တွင် ဖွင့်ပါ။";
            } else {
                $reply = 'This SafeBite connection link is invalid or expired. Start again from reminder settings.';
            }

            $this->replySafely($chatId, $reply);

            return response()->json(['ok' => true]);
        }

        if (preg_match('/^\/(?:stop|disconnect)(?:@[A-Za-z0-9_]+)?(?:\s.*)?$/', trim($text)) === 1) {
            $disconnected = $this->subscriptions->disconnectTelegramChat($chatId);
            $reply = $disconnected === []
                ? 'There are no SafeBite reminders connected to this Telegram chat.'
                : 'SafeBite reminders are disconnected for this Telegram chat.';
            $this->replySafely($chatId, $reply);
        }

        return response()->json(['ok' => true]);
    }

    private function replySafely(string $chatId, string $text): void
    {
        try {
            $this->delivery->sendTelegramMessage($chatId, $text);
        } catch (\Throwable $exception) {
            Log::warning('SafeBite Telegram bot reply failed.', [
                'exception' => $exception::class,
            ]);
        }
    }
}
