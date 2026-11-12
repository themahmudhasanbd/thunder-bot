<?php

namespace App\Notifications\ThunderBot;

use App\Models\Subscription;
use Illuminate\Notifications\Messages\MailMessage;

class TrialEnding extends BillingNotification
{
    public function __construct(
        public Subscription $subscription,
        public int $daysLeft,
    ) {}

    public function toMail(object $notifiable): MailMessage
    {
        $ends = $this->subscription->trial_ends_at?->format('d M Y, h:i A') ?? 'soon';

        return $this->brand((new MailMessage)
            ->subject("Your Thunder Bot trial ends in {$this->daysLeft} days")
            ->greeting("Hello {$notifiable->name},")
            ->line("Your free trial of the {$this->subscription->plan?->name} plan ends on {$ends}.")
            ->line('To keep your bot running without interruption, pay for a plan from the Billing page before the trial ends.'));
    }
}
