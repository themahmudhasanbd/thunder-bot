<?php

namespace App\Models;

use App\Services\ThunderBot\MessengerClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class Page extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = [
        'encrypted_token',
    ];

    protected $casts = [
        'webhook_subscribed' => 'boolean',
        'bot_enabled' => 'boolean',
    ];

    public function workspace()
    {
        return $this->belongsTo(Workspace::class);
    }

    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }

    /** Decrypted page access token for the Send API. */
    public function getDecryptedTokenAttribute(): ?string
    {
        if (empty($this->encrypted_token)) {
            return null;
        }

        try {
            return Crypt::decryptString($this->encrypted_token);
        } catch (\Throwable) {
            return null;
        }
    }

    public function messengerClient(): MessengerClient
    {
        return new MessengerClient($this);
    }
}
