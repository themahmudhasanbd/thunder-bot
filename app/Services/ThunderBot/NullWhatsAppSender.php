<?php

namespace App\Services\ThunderBot;

use App\Contracts\WhatsAppSender;
use Illuminate\Support\Facades\Log;

/**
 * Null implementation: logs instead of sending. Swap for a real
 * provider-backed class once a WhatsApp sender is configured.
 */
class NullWhatsAppSender implements WhatsAppSender
{
    public function send(string $msisdn, string $message): bool
    {
        Log::info('thunderbot.whatsapp.stub_send', [
            'msisdn' => $msisdn,
            'message' => mb_substr($message, 0, 160),
        ]);

        return true;
    }
}
