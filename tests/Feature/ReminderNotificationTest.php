<?php

namespace Tests\Feature;

use App\Mail\ReminderNotification;
use Tests\TestCase;

class ReminderNotificationTest extends TestCase
{
    public function test_daily_reminder_shows_the_message_website_link_and_unsubscribe_link(): void
    {
        config(['mail.from.address' => 'sender@example.com', 'mail.from.name' => 'Laravel']);

        $mail = new ReminderNotification('https://example.com/unsubscribe', 'https://example.com/one-click', 'https://safebite-vision.vercel.app/');

        $mail->assertFrom('sender@example.com', 'SafeBite');
        $mail->assertHasSubject('SafeBite — ယနေ့အတွက် စားသောက်မှု သတိပေးချက်');
        $mail->assertSeeInHtml('SafeBite');
        $mail->assertSeeInHtml('နေ့စဉ် သတိပေးချက်');
        $mail->assertSeeInHtml('ဒီနေ့ စားသောက်ခဲ့တာလေးတွေ မှတ်တမ်းမတင်ရသေးဘူးနော်။');
        $mail->assertSeeInHtml('SafeBite ဝဘ်ဆိုဒ်ကို ဖွင့်ပြီး');
        $mail->assertSeeInHtml('https://example.com/unsubscribe');
        $mail->assertSeeInHtml('href="https://safebite-vision.vercel.app/"', false);
        $this->assertSame('<https://example.com/one-click>', $mail->headers()->text['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $mail->headers()->text['List-Unsubscribe-Post']);
    }
}
