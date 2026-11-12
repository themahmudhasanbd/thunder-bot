<?php

namespace App\Notifications\ThunderBot;

use Illuminate\Notifications\Messages\MailMessage;

class LimitWarning extends BillingNotification
{
    public function __construct(
        public string $metricLabel,
        public int $used,
        public int $limit,
        public int $pct,
        public string $resetDate,
    ) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->brand((new MailMessage)
            ->subject("Usage warning: {$this->metricLabel} at {$this->pct}%")
            ->greeting("Hello {$notifiable->name},")
            ->line("You have used {$this->used} of {$this->limit} {$this->metricLabel} ({$this->pct}%).")
            ->line("Usage resets on {$this->resetDate}. Upgrade your plan from the Billing page to raise your limits."));
    }
}
