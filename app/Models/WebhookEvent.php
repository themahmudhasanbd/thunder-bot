<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Processed Messenger webhook event keys — payload-level idempotency so
 * Meta redeliveries never double-dispatch the queue job.
 */
class WebhookEvent extends Model
{
    public $timestamps = false;

    protected $guarded = [];
}