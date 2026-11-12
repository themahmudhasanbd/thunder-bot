<?php

namespace App\Mail;

use App\Models\Order;
use App\Models\Workspace;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Notifies a store owner that a new COD order arrived via chat.
 * Sent best-effort from the order flow — failures are logged, never fatal.
 */
class OrderPlacedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Order $order,
        public ?Workspace $workspace = null,
    ) {}

    public function envelope(): Envelope
    {
        $store = $this->workspace?->setting('business_name') ?? $this->workspace?->name ?? 'Thunder Bot';

        return new Envelope(
            subject: "New order {$this->order->order_number} — {$store}",
        );
    }

    public function content(): Content
    {
        return new Content(text: 'emails.order-placed-text');
    }
}