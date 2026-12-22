<?php

namespace Tests\Feature;

use App\Mail\ReminderNotification;
use Tests\TestCase;

class ReminderNotificationTest extends TestCase
{
    public function test_daily_reminder_shows_the_product_name_message_and_unsubscribe_link(): void
    {
        config(['mail.from.address' => 'sender@example.com', 'mail.from.name' => 'Laravel']);

        $mail = new ReminderNotification('https://example.com/unsubscribe', 'https://example.com/one-click');

        $mail->assertFrom('sender@example.com', 'ချင့်ချိန်စား');
        $mail->assertHasSubject('ချင့်ချိန်စား — ယနေ့အတွက် စားသောက်မှု သတိပေးချက်');
        $mail->assertSeeInHtml('ချင့်ချိန်စား');
        $mail->assertSeeInHtml('ဒီနေ့အတွက် စားသောက်မှုမှတ်တမ်း မရှိသေးပါ။');
        $mail->assertSeeInHtml('https://example.com/unsubscribe');
        $this->assertSame('<https://example.com/one-click>', $mail->headers()->text['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $mail->headers()->text['List-Unsubscribe-Post']);
    }
}
