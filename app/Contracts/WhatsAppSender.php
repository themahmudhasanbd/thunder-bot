<?php

namespace App\Contracts;

/**
 * WhatsApp/SMS escalation channel stub.
 *
 * BD merchants barely use email, so payment-due and payment-verified
 * messages should eventually go through WhatsApp too. No provider is
 * wired up yet — implement this interface when a sender is chosen.
 */
interface WhatsAppSender
{
    /**
     * @return bool whether the message was accepted by the provider
     */
    public function send(string $msisdn, string $message): bool;
}
