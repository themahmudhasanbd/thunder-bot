A customer chat was handed off to a human agent.

Store: {{ $workspace?->setting('business_name') ?? $workspace?->name ?? 'Thunder Bot' }}
Reason: {{ $reason !== '' ? $reason : '—' }}
Conversation: {{ $conversation->id }}
PSID: {{ $conversation->psid }}
Page: {{ $conversation->page?->name ?? '—' }}
At: {{ $conversation->updated_at }}

Handoff notes:
{{ $conversation->handoff_notes ?? '—' }}

View and reply in the Thunder Bot dashboard: {{ config('app.url') }}/client/handoffs
