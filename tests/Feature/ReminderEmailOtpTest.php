<?php

namespace Tests\Feature;

use App\Mail\ReminderEmailOtp;
use Tests\TestCase;

class ReminderEmailOtpTest extends TestCase
{
    public function test_verification_email_uses_the_product_name_and_shows_the_code_and_expiry(): void
    {
        config(['mail.from.address' => 'sender@example.com', 'mail.from.name' => 'Laravel']);

        $mail = new ReminderEmailOtp('012345', 120);

        $mail->assertFrom('sender@example.com', 'ချင့်ချိန်စား');
        $mail->assertHasSubject('ချင့်ချိန်စား အီးမေးလ်အတည်ပြုကုဒ်');
        $mail->assertSeeInHtml('ချင့်ချိန်စား');
        $mail->assertSeeInHtml('012345');
        $mail->assertSeeInHtml('2 မိနစ်');
    }
}
