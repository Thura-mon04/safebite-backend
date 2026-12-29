<?php

namespace App\Services;

use App\Mail\ReminderEmailOtp;
use App\Mail\ReminderEmailVerification;
use App\Mail\ReminderNotification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

class ReminderDeliveryService
{
    public function emailConfigured(): bool
    {
        return ! in_array(config('mail.default'), ['log', 'array'], true)
            && filter_var(config('mail.from.address'), FILTER_VALIDATE_EMAIL) !== false;
    }

    public function telegramConfigured(): bool
    {
        return (string) config('services.telegram.bot_token') !== ''
            && (string) config('services.telegram.bot_username') !== ''
            && (string) config('services.telegram.webhook_secret') !== '';
    }

    public function sendEmailVerification(string $email, string $token): void
    {
        if (! $this->emailConfigured()) {
            throw new RuntimeException('Email delivery is not configured.');
        }

        $url = route('reminders.email-verification.show', ['token' => $token]);

        Mail::to($email)->send(new ReminderEmailVerification($url));
    }

    public function sendEmailOtp(string $email, string $otp): void
    {
        if (! $this->emailConfigured()) {
            throw new RuntimeException('Email delivery is not configured.');
        }

        Mail::to($email)->send(new ReminderEmailOtp($otp));
    }

    /** @param array{id: string, channel: string, email?: string|null, telegram_chat_id?: string|null} $subscription */
    public function sendReminder(array $subscription, string $unsubscribeToken): void
    {
        $websiteUrl = (string) config('app.website_url');

        if ($subscription['channel'] === 'email') {
            if (! $this->emailConfigured()) {
                throw new RuntimeException('Email delivery is not configured.');
            }

            $email = $subscription['email'] ?? null;

            if (! is_string($email) || $email === '') {
                throw new RuntimeException('Email reminder subscription has no verified address.');
            }

            $unsubscribeUrl = route('reminders.email-unsubscribe.show', ['token' => $unsubscribeToken]);
            $oneClickUnsubscribeUrl = route('api.reminders.email-unsubscribe', ['token' => $unsubscribeToken]);
            Mail::to($email)->send(new ReminderNotification($unsubscribeUrl, $oneClickUnsubscribeUrl, $websiteUrl));

            return;
        }

        $chatId = $subscription['telegram_chat_id'] ?? null;

        if (! is_string($chatId) || $chatId === '') {
            throw new RuntimeException('Telegram reminder subscription has no verified chat.');
        }

        $this->sendTelegramMessage($chatId, "ဒီနေ့ စားသောက်ခဲ့တာလေးတွေ မှတ်တမ်းမတင်ရသေးဘူးနော်။ အချိန်ရတဲ့အခါ SafeBite ဝဘ်ဆိုဒ်ကို ဖွင့်ပြီး မှတ်တမ်းတင်ထားလိုက်ပါ 😊\n\n".$websiteUrl);
    }

    public function telegramStartUrl(string $token): ?string
    {
        $username = trim((string) config('services.telegram.bot_username'), '@');

        if ($username === '') {
            return null;
        }

        return 'https://t.me/'.$username.'?start='.$token;
    }

    public function sendTelegramMessage(string $chatId, string $text): void
    {
        $token = (string) config('services.telegram.bot_token');

        if ($token === '') {
            throw new RuntimeException('Telegram bot is not configured.');
        }

        $response = Http::timeout(10)->post('https://api.telegram.org/bot'.$token.'/sendMessage', [
            'chat_id' => $chatId,
            'text' => $text,
        ]);

        if ($response->failed() || $response->json('ok') !== true) {
            throw new RuntimeException('Telegram rejected the reminder delivery with HTTP '.$response->status().'.');
        }
    }
}
