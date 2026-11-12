<?php

namespace App\Notifications\ThunderBot;

use App\Models\Invoice;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Base for all Thunder Bot billing notifications. Mail is the auditable
 * primary channel; a WhatsApp/SMS escalation channel can be added later
 * for BD merchants (see App\Contracts\WhatsAppSender stub).
 */
abstract class BillingNotification extends Notification
{
    use Queueable;

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    protected function brand(MailMessage $mail): MailMessage
    {
        return $mail->from(config('mail.from.address'), config('mail.from.name') ?? 'Thunder Bot');
    }

    protected function taka(float $amount): string
    {
        return '৳'.number_format($amount, 2);
    }

    protected function invoiceLine(Invoice $invoice): string
    {
        $period = $invoice->period_start && $invoice->period_end
            ? $invoice->period_start->format('d M Y').' – '.$invoice->period_end->format('d M Y')
            : 'one-time';

        return "Invoice {$invoice->number} — {$invoice->plan?->name} ({$period}) — {$this->taka((float) $invoice->amount)}";
    }
}
