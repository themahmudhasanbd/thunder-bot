<?php

namespace App\Notifications\ThunderBot;

use App\Models\Subscription;
use Illuminate\Notifications\Messages\MailMessage;

class SubscriptionExpiring extends BillingNotification
{
    public function __construct(
        public Subscription $subscription,
        public int $daysLeft,
    ) {}

    public function toMail(object $notifiable): MailMessage
    {
        $ends = $this->subscription->ends_at?->format('d M Y, h:i A') ?? 'soon';

        return $this->brand((new MailMessage)
            ->subject("Your Thunder Bot subscription expires in {$this->daysLeft} days")
            ->greeting("Hello {$notifiable->name},")
            ->line("Your {$this->subscription->plan?->name} plan subscription expires on {$ends}.")
            ->line('Renew from the Billing page to avoid any interruption to your bot.'));
    }
}
