<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\URL;

/**
 * Password-reset link mail. Sent best-effort from the forgot-password
 * flow — failures are logged, never fatal, and the endpoint always
 * returns {ok:true} so accounts can't be enumerated.
 */
class PasswordResetMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $token,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Reset your Thunder Bot password',
        );
    }

    public function content(): Content
    {
        return new Content(
            text: 'emails.password-reset-text',
            with: ['reset_url' => $this->resetUrl()],
        );
    }

    public function resetUrl(): string
    {
        return rtrim((string) config('app.url'), '/')
            .'/reset-password?token='.$this->token
            .'&email='.urlencode($this->user->email);
    }
}
