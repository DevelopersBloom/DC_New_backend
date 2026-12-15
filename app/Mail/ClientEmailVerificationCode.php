<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The 6-digit code that confirms a client's e-mail address. Sent synchronously,
 * not queued: the operator waits for it with the client at the desk.
 */
class ClientEmailVerificationCode extends Mailable
{
    use Queueable;

    public const BRAND = 'Acredit';

    public string $brand = self::BRAND;

    public function __construct(public string $code, public int $minutes)
    {
    }

    public function envelope()
    {
        return new Envelope(
            // The sender's name is always the brand; the address comes from MAIL_FROM_ADDRESS.
            from: new Address((string) config('mail.from.address'), self::BRAND),
            subject: 'Ձեր հաստատման կոդը | ' . self::BRAND,
        );
    }

    public function content()
    {
        return new Content(
            view: 'mail.client_email_verification_code',
            text: 'mail.client_email_verification_code_text',
        );
    }
}
