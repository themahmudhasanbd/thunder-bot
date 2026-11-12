<?php

namespace App\Notifications\ThunderBot;

use App\Models\Invoice;
use App\Models\Subscription;
use Illuminate\Notifications\Messages\MailMessage;

class PlanChanged extends BillingNotification
{
    public function __construct(
        public Subscription $subscription,
        public ?string $oldPlanName,
        public string $direction, // upgrade|downgrade
        public ?Invoice $adjustmentInvoice = null,
    ) {}

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject("Your Thunder Bot plan was changed to {$this->subscription->plan?->name}")
            ->greeting("Hello {$notifiable->name},")
            ->line("Your plan was changed from {$this->oldPlanName} to {$this->subscription->plan?->name} ({$this->direction}).");

        if ($this->direction === 'upgrade') {
            $mail->line('The upgrade is effective immediately.');
        } else {
            $effective = $this->subscription->starts_at?->format('d M Y') ?? 'the end of your current cycle';
            $mail->line("The downgrade takes effect on {$effective} — your current plan stays active until then. No refund is issued for downgrades.");
        }

        if ($this->adjustmentInvoice) {
            $mail->line('Adjustment invoice: '.$this->invoiceLine($this->adjustmentInvoice));
        }

        return $this->brand($mail);
    }
}
