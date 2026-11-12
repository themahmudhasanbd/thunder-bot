<?php

namespace App\Notifications\ThunderBot;

use App\Models\Receipt;
use App\Models\SubscriptionPayment;
use Illuminate\Notifications\Messages\MailMessage;

class PaymentVerified extends BillingNotification
{
    public function __construct(
        public SubscriptionPayment $payment,
        public Receipt $receipt,
    ) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->brand((new MailMessage)
            ->subject("Payment verified — receipt {$this->receipt->number}")
            ->greeting("Hello {$notifiable->name},")
            ->line("Your payment of {$this->taka((float) $this->payment->amount)} via {$this->payment->method} (TrxID {$this->payment->trx_id}) has been verified.")
            ->line("Receipt: {$this->receipt->number} (invoice {$this->payment->invoice?->number}).")
            ->line('Your subscription is now active. Thank you!'));
    }
}
