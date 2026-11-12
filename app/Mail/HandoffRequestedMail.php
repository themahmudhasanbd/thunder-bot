<?php

namespace App\Mail;

use App\Models\Conversation;
use App\Models\Workspace;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Notifies the store team that a chat was handed off to a human agent.
 * Sent best-effort from handoff_to_human — failures are logged, never
 * fatal. Only sent when the workspace has handoff_notify_email enabled
 * and a handoff_notification_email address configured.
 */
class HandoffRequestedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Conversation $conversation,
        public ?Workspace $workspace = null,
        public string $reason = '',
    ) {}

    public function envelope(): Envelope
    {
        $store = $this->workspace?->setting('business_name') ?? $this->workspace?->name ?? 'Thunder Bot';

        return new Envelope(
            subject: "Human handoff requested — {$store}",
        );
    }

    public function content(): Content
    {
        return new Content(text: 'emails.handoff-requested-text');
    }
}
