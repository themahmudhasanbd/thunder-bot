<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Order extends Model
{
    protected static function booted(): void
    {
        // Every order gets a TB-#### number, no matter how it is created.
        static::creating(function (Order $order) {
            if (empty($order->order_number)) {
                $order->order_number = static::nextOrderNumber();
            }
        });
    }

    use HasUuids;

    protected $guarded = [];

    public const STATUSES = [
        'pending', 'confirmed', 'preparing', 'shipped', 'delivered', 'cancelled',
    ];

    protected $casts = [
        'items' => 'array',
        'total' => 'decimal:2',
        'courier_meta' => 'array',
        'courier_booked_at' => 'datetime',
        'advance_amount' => 'decimal:2',
    ];

    public function workspace()
    {
        return $this->belongsTo(Workspace::class);
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    /**
     * Generate the next order number: TB-<sequence>.
     * Postgres uses a dedicated sequence; other drivers fall back to max()+1.
     */
    public static function nextOrderNumber(): string
    {
        if (DB::getDriverName() === 'pgsql') {
            $n = (int) DB::selectOne("SELECT nextval('order_number_seq') AS n")->n;

            return 'TB-'.$n;
        }

        $max = static::query()
            ->where('order_number', 'like', 'TB-%')
            ->orderByRaw('CAST(SUBSTR(order_number, 4) AS INTEGER) DESC')
            ->value('order_number');

        $n = $max ? ((int) substr($max, 3)) + 1 : 1001;

        return 'TB-'.$n;
    }

    /** Dashboard shape for an order. */
    public function toDashboardArray(): array
    {
        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'customer_name' => $this->customer_name,
            'customer_phone' => $this->customer_phone,
            'customer_address' => $this->customer_address,
            'items' => $this->items ?? [],
            'total' => $this->total,
            'currency' => $this->currency,
            'status' => $this->status,
            'source' => $this->source,
            'conversation_id' => $this->conversation_id,
            'advance_amount' => $this->advance_amount,
            'advance_status' => $this->advance_status ?? 'none',
            'courier_provider' => $this->courier_provider,
            'courier_tracking_id' => $this->courier_tracking_id,
            'courier_status' => $this->courier_status,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}