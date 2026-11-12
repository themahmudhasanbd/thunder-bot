<?php

namespace App\Notifications\ThunderBot;

use App\Models\Invoice;
use Illuminate\Notifications\Messages\MailMessage;

class PaymentReminder extends BillingNotification
{
    public function __construct(
        public Invoice $invoice,
        public int $daysOverdue,
        public int $stage, // 1|2|3
    ) {}

    public function toMail(object $notifiable): MailMessage
    {
        $tone = match ($this->stage) {
            1 => 'This is a friendly reminder that',
            2 => 'This is a formal reminder that',
            default => 'FINAL NOTICE:',
        };

        return $this->brand((new MailMessage)
            ->subject("Payment overdue ({$this->daysOverdue} days) — invoice {$this->invoice->number}")
            ->greeting("Hello {$notifiable->name},")
            ->line("{$tone} {$this->invoiceLine($this->invoice)} is {$this->daysOverdue} days overdue.")
            ->line('Please pay via bKash / Nagad / Rocket and submit your TrxID from the Billing page as soon as possible to avoid service interruption.'));
    }
}
