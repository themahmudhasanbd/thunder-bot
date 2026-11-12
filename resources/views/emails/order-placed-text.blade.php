A new cash-on-delivery order arrived via Messenger chat.

Store: {{ $workspace?->setting('business_name') ?? $workspace?->name ?? 'Thunder Bot' }}
Order: {{ $order->order_number }}
Status: {{ $order->status }}

Customer: {{ $order->customer_name }}
Phone: {{ $order->customer_phone }}
Address: {{ $order->customer_address ?? '—' }}

Items:
@foreach (($order->items ?? []) as $item)
- {{ $item['name'] ?? 'Item' }} x{{ $item['qty'] ?? 1 }} = {{ $order->currency }}{{ number_format((float) ($item['line_total'] ?? 0), 2) }}
@endforeach

Total: {{ $order->currency }}{{ number_format((float) $order->total, 2) }}
Placed: {{ $order->created_at }}

View and manage this order in the Thunder Bot dashboard: {{ config('app.url') }}/client/orders
