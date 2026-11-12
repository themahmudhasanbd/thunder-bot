# Thunder Bot — Queue Operations

## Setup
- Driver: `database` (no Redis on the VPS). Jobs table + `failed_jobs` table in the `thunderbot` Postgres DB.
- Worker: PM2 process `thunder-bot-queue` → `php /var/www/thunder-bot/artisan queue:work --sleep=3 --tries=3` (auto-restarts, `pm2 save` persisted).
- `retry_after`: 90s (`config/queue.php`, database connection) — a job reserved longer than 90s is released back to the queue.

## Job policy (`App\Jobs\ProcessMessengerEvent`)
- `tries = 3`, `backoff() = [10, 60, 300]` — waits 10s, 60s, 5min between attempts.
- After the 3rd failure the job moves to `failed_jobs`; nothing is silently dropped.
- Webhook POSTs return `200 EVENT_RECEIVED` immediately after dispatch — Meta never waits on AI processing.

## Monitoring
- `GET /api/health` → `queue_pending` / `queue_failed` counts. `status: degraded` if DB is down.
- Admin: `GET /api/admin/queue` lists pending count + last 50 failed jobs (truncated exception).
- Admin: `POST /api/admin/queue/retry/{id}` re-queues one failed job (`404` when unknown).

## Ops commands (on the VPS)
- Status: `pm2 describe thunder-bot-queue` / `pm2 logs thunder-bot-queue --lines 50`
- Restart worker (e.g. after deploy): `pm2 restart thunder-bot-queue`
- Drain check: `php /var/www/thunder-bot/artisan queue:monitor` — or watch `queue_pending` in `/api/health`.
- Manually retry all failed: `php /var/www/thunder-bot/artisan queue:retry all`
- Purge failed table: `php /var/www/thunder-bot/artisan queue:flush` (destructive — only when the failures are understood).

## Failure modes
- Worker down (PM2 offline) → webhook still 200s, but `queue_pending` grows. Alert on `queue_pending > 50` for > 5 min.
- Repeated AI-provider errors → jobs land in `failed_jobs`; inspect exception, fix config, then `queue:retry all`.
- DB down → health reports `degraded`/503; worker crashes and PM2 restarts it in a loop until DB recovers.