<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ReminderEmailOtp extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $otp, public int $expiresInSeconds = 180) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), 'ချင့်ချိန်စား'),
            subject: 'ချင့်ချိန်စား အီးမေးလ်အတည်ပြုကုဒ်',
        );
    }

    public function content(): Content
    {
        return new Content(view: 'mail.reminders.email-otp');
    }
}
