<?php

namespace App\Notifications\ThunderBot;

use App\Models\Invoice;
use Illuminate\Notifications\Messages\MailMessage;

class InvoiceIssued extends BillingNotification
{
    public function __construct(public Invoice $invoice) {}

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject("Invoice {$this->invoice->number} — Thunder Bot subscription")
            ->greeting("Hello {$notifiable->name},")
            ->line($this->invoiceLine($this->invoice))
            ->line('Please pay by '.$this->invoice->due_at->format('d M Y, h:i A').' via bKash / Nagad / Rocket "send money", then submit your TrxID from the Billing page ("I\'ve paid").');

        if ($this->invoice->amount && (float) $this->invoice->amount > 0) {
            $mail->line('Amount due: '.$this->taka((float) $this->invoice->amount));
        }

        return $this->brand($mail)->line('Thank you for using Thunder Bot.');
    }
}
