<?php

namespace App\Notifications\ThunderBot;

use App\Models\SubscriptionPayment;
use Illuminate\Notifications\Messages\MailMessage;

class PaymentRejected extends BillingNotification
{
    public function __construct(
        public SubscriptionPayment $payment,
        public string $reason,
    ) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->brand((new MailMessage)
            ->subject("Payment claim needs attention — TrxID {$this->payment->trx_id}")
            ->greeting("Hello {$notifiable->name},")
            ->line("We could not verify your payment claim (TrxID {$this->payment->trx_id}, {$this->taka((float) $this->payment->amount)}).")
            ->line('Reason: '.$this->reason)
            ->line('Please check the TrxID and submit a new claim from the Billing page, or contact the Thunder Nexus team.'));
    }
}
