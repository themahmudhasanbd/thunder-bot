# Thunder Bot — Dashboard API Contract

Base URL: `https://bot.thundernexus.com/api`
All dashboard endpoints (except `POST /login`) require:

```
Authorization: Bearer <sanctum-token>
```

IDs for workspaces, pages, product sources, conversations and messages are UUIDs.
All responses are JSON. Paginated responses use Laravel's paginator shape
(`data`, `current_page`, `last_page`, `per_page`, `total`, ...).

Roles: `admin` (Thunder Nexus staff — full platform access) and `client`
(client account — strictly scoped to their own `workspace_id`).

---

## Auth

### POST /login
Public. Exchange credentials for a Sanctum token.

Request:
```json
{ "email": "admin@thundernexus.com", "password": "********" }
```

Response `200`:
```json
{
  "token": "1|AbCdEf...",
  "user": { "id": 1, "name": "TN Admin", "email": "admin@thundernexus.com", "role": "admin", "workspace_id": null }
}
```

Errors: `401 { "message": "Invalid credentials." }`, `403` when the account was
deactivated (`{ "message": "This account has been deactivated." }`), `422` validation.
Login is rate-limited: max **5 attempts per minute** per IP (`429` beyond that).

### POST /logout
Auth required. Revokes the current token. Response `204` (empty).

### GET /me
Auth required. Response `200`: `{ "user": { "id", "name", "email", "role", "workspace_id" } }`.

### POST /auth/password
Auth required, throttled 5/min. Body: `{ "current_password", "new_password", "new_password_confirmation" }` (min 8) → `200 { "ok": true }`; `422` when the current password is wrong.

### PUT /auth/profile
Auth required. Body: `{ "name", "email" }` (email unique except self) → `200 { "user" }`.

### POST /auth/forgot-password
Public, throttled 5/min. Body: `{ "email" }` → **always** `200 { "ok": true }` (no account enumeration). When the account exists and is active, a sha256-hashed single-use token (60-min expiry, stored in `password_resets`) is emailed as a reset link. NOTE: production mail delivery requires a real mailer — see "Mail deliverability" note below.

### POST /auth/reset-password
Public. Body: `{ "email", "token", "new_password", "new_password_confirmation" }` → `200 { "ok": true }`. The token is deleted after use; expired/unknown tokens → `422`.

### Two-factor authentication (TOTP, opt-in)
| Method | Path | Description |
|---|---|---|
| POST | `/auth/2fa/setup` | Auth. Starts enrollment: stores a fresh secret (**not enabled yet**) → `200 { "otpauth_uri", "qr_svg", "backup_codes": ["..."] }` (8 single-use codes, shown once) |
| POST | `/auth/2fa/confirm` | Auth. Body `{ "code" }` → verifies against the pending secret and enables 2FA → `200 { "ok": true, "totp_enabled": true }`; `422` on wrong code |
| POST | `/auth/2fa/disable` | Auth. Body `{ "code" }` (TOTP **or** backup code) → disables 2FA and clears the secret + codes → `200 { "ok": true, "totp_enabled": false }` |
| POST | `/auth/2fa/backup-codes/regenerate` | Auth. Voids old codes → `200 { "backup_codes": ["..."] }` (8 new ones) |
| POST | `/auth/2fa/verify` | Public, throttled 5/min. Body `{ "challenge", "code" }` → exchanges the login challenge for the normal login response (`200 { "token", "user" }`). Accepts a backup code in place of TOTP (single-use, then removed). Challenges are single-use (`jti` burned in cache on success) — replay inside the 5-min window → `422`. `422` on invalid/expired challenge or wrong code |

When 2FA is enabled, `POST /login` no longer returns a token: it returns `202 { "requires_2fa": true, "challenge": "<signed, 5-minute token>" }`. The client then calls `POST /auth/2fa/verify`.

### Personal API tokens
| Method | Path | Description |
|---|---|---|
| GET | `/auth/tokens` | Auth. `200 { "tokens": [ { "id", "name", "abilities", "last_used_at", "expires_at", "created_at" } ] }` — plaintext is never returned |
| POST | `/auth/tokens` | Auth. Body `{ "name", "expires_in_days"?, "abilities"? }` (default 90d, max 365; abilities default `['*']`, allowed: `*`, `mcp:read`, `mcp:write`) → `201 { "token": "<plaintext, shown ONCE>", "id", "name", "expires_at" }`. Tokens inherit the user's role |
| DELETE | `/auth/tokens/{id}` | Auth. Revokes the token → `204` (`404` when it isn't yours) |

Token lifetime for login + personal tokens comes from the `token_lifetime_days` platform setting (default 90, 1–365).

---

## Admin endpoints — `auth:sanctum` + `role=admin`
Prefix: `/api/admin`. A non-admin token gets `403`.

### Workspaces

| Method | Path | Description |
|---|---|---|
| GET | `/admin/workspaces` | Paginated list (15/page), each with `pages_count`, `product_sources_count` |
| POST | `/admin/workspaces` | Create. Body: `{ "name": "Acme", "slug": "acme" }` (`slug`: alpha_dash, unique) → `201 { "workspace" }` |
| GET | `/admin/workspaces/{workspace}` | Detail incl. `pages[]` (`id, page_id, name, bot_enabled, webhook_subscribed, has_token`) and `product_sources[]` (`id, name, type`) |
| PUT | `/admin/workspaces/{workspace}` | Update `name`/`slug` → `200 { "workspace" }` |
| DELETE | `/admin/workspaces/{workspace}` | Delete → `204` |

### Pages (nested under workspace)
Page access tokens are **write-only**: POST/PUT accept a raw `page_token`, the
server encrypts it (`Crypt`) into `encrypted_token`. Responses never contain the
token — only `has_token: true/false`.

Direct (non-OAuth) connect: the token is **validated against the Graph API
before anything is stored** — `422` when it is invalid/expired or belongs to a
different Page. The page `name` is pulled from Meta when omitted, and webhooks
are subscribed best-effort (same as the OAuth flow), reflected in
`webhook_subscribed`. Token rotation via PUT re-validates the same way: a bad
token never replaces a good one.

| Method | Path | Description |
|---|---|---|
| GET | `/admin/workspaces/{workspace}/pages` | Paginated pages of the workspace |
| POST | `/admin/workspaces/{workspace}/pages` | Body: `{ "page_id": "123", "name": "Acme", "page_token": "EAAG...", "bot_enabled": true }` → `201 { "page" }` |
| GET | `/admin/workspaces/{workspace}/pages/{page}` | Single page (404 if it belongs to another workspace) |
| PUT | `/admin/workspaces/{workspace}/pages/{page}` | Update `name`, `bot_enabled`, `webhook_subscribed`; supply `page_token` to rotate the token |
| DELETE | `/admin/workspaces/{workspace}/pages/{page}` | Delete → `204` |

Page shape: `{ "id", "workspace_id", "page_id", "name", "bot_enabled", "webhook_subscribed", "has_token", "created_at", "updated_at" }`.

### Product sources (nested under workspace)

| Method | Path | Description |
|---|---|---|
| GET | `/admin/workspaces/{workspace}/product-sources` | Paginated list |
| POST | `/admin/workspaces/{workspace}/product-sources` | Body: `{ "name", "type", "config": {}, "bot_persona": "...", "knowledge_base": [ {"q","a"} ] }`. `type` must be one of `GET /admin/adapters` → `201` |
| GET | `/admin/workspaces/{workspace}/product-sources/{productSource}` | Single |
| PUT | `/admin/workspaces/{workspace}/product-sources/{productSource}` | Update (same validation) |
| DELETE | `/admin/workspaces/{workspace}/product-sources/{productSource}` | Delete → `204` |

Product source shape: `{ "id", "workspace_id", "name", "type", "config", "bot_persona", "knowledge_base", "created_at", "updated_at" }`.

### GET /admin/adapters
Lists registered product-source backend types (from `ProductSourceRegistry::supportedTypes()`).
Response `200`:
```json
{ "data": [ { "type": "manual", "label": "Manual" } ] }
```
Use this to populate the "backend type" dropdown when creating a product source.

### GET /admin/conversations
Paginated (default 20/page, `?page=&per_page=` up to 100), newest first. Query filters: `?workspace_id=`, `?page_id=` (the
internal UUID), `?has_handoff=1`, `?status=open|closed` (`open` = bot handling, `closed` = handed off),
`?search=` (PSID or message text). Each item includes `page: { id, page_id, name, workspace_id }`.

### GET /admin/conversations/{conversation}
`200 { "conversation": { ..., "messages": [ { "id", "direction": "in|out", "body", "payload", "created_at" } ], "page": {...} } }`.

### GET /admin/handoffs
Conversations where `handoff_notes` is not null (bot asked for a human).
Optional `?workspace_id=`. Paginated (20/page), each with `page` relation.

### POST /admin/conversations/{conversation}/reply
Send a manual reply as the Page. Goes through the same 24h/opt-out
suppression as the bot — when suppressed nothing is sent and the response
explains why instead of erroring.
Body: `{ "text": "..." }` (max 2000).
- `200 { "message": { "id", "direction": "out", "sender": "page", "body", "created_at" } }` when sent.
- `200 { "message": null, "suppressed": "opted_out" | "outside_24h_window" }` when suppressed.
- `502` when Meta rejects the send.

### Orders (platform-wide)

| Method | Path | Description |
|---|---|---|
| GET | `/admin/orders` | Paginated (default 25/page, `?page=&per_page=` up to 100), newest first. Filters: `?status=`, `?workspace_id=`, `?search=` (order number, customer name, phone). Each item includes `workspace: { id, name }` |
| GET | `/admin/orders/export` | Streamed CSV honoring the same filters (throttled 10/min, isolated `export` bucket; formula-injection sanitized) |
| PUT | `/admin/orders/{order}` | Update `status` only (`pending\|confirmed\|shipped\|delivered\|cancelled`) → `200 { "order" }` |

Order shape: `{ "id", "order_number": "TB-1001", "customer_name", "customer_phone", "customer_address", "items": [ { "product_id", "name", "price", "qty", "line_total" } ], "total", "currency": "৳", "status", "source": "chat\|manual", "conversation_id", "created_at" }`.

### Users

| Method | Path | Description |
|---|---|---|
| GET | `/admin/users` | Paginated (20/page). Each item includes `is_active` and `workspace: { id, name } \| null` |
| POST | `/admin/users` | Create. Body: `{ "name", "email", "password" (min 8), "role": "admin\|client", "workspace_name" }`. `role=client` auto-provisions a workspace + empty manual catalog → `201 { "user", "workspace" }` |
| PUT | `/admin/users/{user}` | Update `name`/`email`/`password`/`role`/`is_active`. Promoting to `client` without a workspace provisions one. Deactivated users get `403` on login and on every API call. |

User shape: `{ "id", "name", "email", "role", "workspace_id", "is_active", "created_at" }`.

### Queue

| Method | Path | Description |
|---|---|---|
| GET | `/admin/queue` | `200 { "pending": <jobs table count>, "failed": [ { "id", "uuid", "queue", "connection", "exception" (truncated), "failed_at" } ] }` (last 50 failed) |
| POST | `/admin/queue/retry/{id}` | Re-queue one failed job → `200 { "message": "Job re-queued." }` (`404` when unknown). `{id}` is the numeric row id from the list above; the server resolves it to the queue failer’s UUID (`database-uuids` driver) before retrying |

### Plans & subscriptions (billing)

Plans define monthly pricing and usage limits. Activation is manual: the
merchant pays offline (bKash) and the admin assigns a subscription.
There is no payment gateway.

Plan limits (all nullable = unlimited when null):
`messages_per_month`, `conversations_per_month`, `ai_tokens_per_month`,
`max_products`, `max_pages`.

| Method | Path | Description |
|---|---|---|
| GET | `/admin/plans` | `200 { "data": [ { "id", "name", "slug", "description", "price_monthly", "currency", "limits" {…}, "is_active", "sort_order", "created_at", "updated_at" } ] }` (ordered by `sort_order`, then name) |
| POST | `/admin/plans` | Body: `{ "name"* , "slug"? (auto from name), "description"?, "price_monthly"? (>=0, default 0), "currency"? (default "BDT"), "limits"? { metric: int>=0 | null }, "is_active"? (default true), "sort_order"? (default 0) }` → `201` plan. `422` on validation errors |
| GET | `/admin/plans/{plan}` | `200` plan |
| PUT | `/admin/plans/{plan}` | Partial update, same rules as store → `200` plan |
| DELETE | `/admin/plans/{plan}` | `204`. `422 { "message" }` when any subscription references the plan (plans with history cannot be deleted — deactivate instead) |
| GET | `/admin/subscriptions?status=` | `200 { "subscriptions": [ { "id", "workspace": { "id", "name" }, "plan": { "id", "name", "slug" }, "status", "starts_at", "ends_at", "trial_ends_at" } ], "meta": { "current_page", "last_page", "per_page", "total" } }`. `?status=trial|active|past_due|cancelled|expired` filters |
| PUT | `/admin/workspaces/{workspace}/subscription` | Upsert: creates a NEW subscription record (history preserved; the workspace's current subscription is always the latest). Body: `{ "plan_id"*, "status"? (default "active"), "starts_at"? (default now), "ends_at"?, "trial_ends_at"?, "notes"? }` → `201 { "message", "subscription": { "id", "workspace_id", "plan_id", "status", "starts_at", "ends_at", "trial_ends_at", "notes" } }` |
| POST | `/admin/workspaces/{workspace}/subscription/cancel` | Body: `{ "mode"*: "end_of_cycle"|"immediate", "reason"? }`. `end_of_cycle` keeps access until `ends_at` (nightly job flips to `cancelled`); `immediate` cancels now → `200 { "subscription": {…} }`. `422` when no subscription |
| POST | `/admin/workspaces/{workspace}/subscription/change-plan` | Upgrade/downgrade with manual-billing policy. Body: `{ "plan_id"* }` → `200 { "subscription", "plan", "direction": "upgrade"|"downgrade", "invoice": { "id", "number", "amount" } | null }`. Upgrade: adjustment invoice `INV-…-ADJ` for the price difference, effective immediately. Downgrade: effective next cycle only, no refund, no invoice |
| GET | `/admin/billing/overview` | `200 { "mrr" (active non-trial monthly sum), "plan_distribution": [ { "plan_id", "plan_name", "count" } ], "trials_in_flight", "overdue_invoices": [ { "id", "number", "workspace_name", "amount", "days_overdue" } ], "expiring_soon": [ { "workspace_name", "plan_name", "ends_at" } ], "revenue_12mo": [ { "month": "YYYY-MM", "total" } ] }` |
| GET | `/admin/payment-claims?status=` | `200 { "claims": [ { "id", "workspace": { "id", "name" }, "invoice": { "id", "number", "amount" }, "method": "bkash"|"nagad"|"rocket"|"cash", "trx_id", "sender_msisdn", "amount", "paid_at", "status", "notes", "created_at" } ], "meta": {…} }`. `?status=pending|verified|rejected` |
| POST | `/admin/payment-claims/{payment}` | Verify a claim (atomic): marks invoice `paid`, issues receipt `REC-YYYY-xxxx`, activates/extends the subscription → `200 { "payment", "receipt": { "id", "number", "amount" }, "subscription": { "id", "status", "plan", "starts_at", "ends_at" } }`. `422` when already verified/rejected |
| POST | `/admin/payment-claims/{payment}/reject` | Body: `{ "reason"* }` → `200 { "payment" }` (status `rejected`; subscription untouched) |
| GET | `/admin/invoices?workspace_id=&status=` | `200 { "invoices": [ { "id", "number", "workspace": { "id", "name" }, "plan": { "id", "name" }, "period_start", "period_end", "amount", "currency", "status": "draft"|"issued"|"paid"|"void", "due_at", "issued_at", "paid_at" } ], "meta": {…} }` |
| POST | `/admin/invoices` | Body: `{ "workspace_id"*, "plan_id"*, "period_start"?, "period_end"?, "amount"? (default plan price), "due_in_days"? (default 3) }` → `201 { "invoice" }`. Numbers are `INV-YYYY-0001` sequential per year |
| POST | `/admin/invoices/{invoice}/void` | Body: `{ "reason"* }` → `200 { "invoice" }`. `422` when already paid |
| GET | `/admin/billing/audit?workspace_id=&action=` | `200 { "logs": [ { "id", "workspace": { "id", "name" }, "actor": { "id", "name" } | null, "actor_type": "admin"|"system", "action", "before", "after", "created_at" } ], "meta": {…} }` |
| GET | `/admin/platform-settings` | `200 { "settings": { "billing_payment_instructions": { "bkash", "nagad", "rocket", "note" }, "uddoktapay_enabled": bool, "uddoktapay_sandbox": bool, "uddoktapay_base_url": string, "uddoktapay_api_key_masked": "****"+last4, "support_email": string\|null, "platform_brand_name": "Thunder Bot", "default_timezone": "Asia/Dhaka", "announcement_enabled": bool, "announcement_message": string\|null, "token_lifetime_days": 90 } }` — the raw UddoktaPay API key is NEVER returned (write-only) |
| PUT | `/admin/platform-settings` | Body: `{ "billing_payment_instructions"?: { "bkash"?, "nagad"?, "rocket"?, "note"? }, "uddoktapay_enabled"?: bool, "uddoktapay_sandbox"?: bool, "uddoktapay_base_url"?: url, "uddoktapay_api_key"?: string, "support_email"?: email, "platform_brand_name"?: string (max 100), "default_timezone"?: string, "announcement_enabled"?: bool, "announcement_message"?: string (max 500), "token_lifetime_days"?: int 1–365 }` → `200 { "settings" }` (same shape as GET). Send `uddoktapay_api_key` ONLY when changing it — empty/missing (or the masked placeholder echoed back) keeps the stored key |
| POST | `/admin/uddoktapay/test-connection` | Probe the configured UddoktaPay credentials (10/min): calls `verify-payment` with a dummy invoice id → `200 { "ok": true, "detail": "…" }` when the gateway is reachable (HTTP 200 + JSON `status` field — even `ERROR` = reachable); `200 { "ok": false, "message": "…" }` on transport failure / non-200 / 401. The API key is never included in the response |
| GET | `/admin/workspaces/{workspace}/usage` | `200 { "plan": {…}, "subscription": { "status", "starts_at", "ends_at", "trial_ends_at" } | null, "usage": [ { "metric", "label", "used", "limit", "unit" } ], "over_limit": bool }`. Usage metrics: `messages_per_month` (outbound AI messages this month), `conversations_per_month` (started this month), `ai_tokens_per_month` (AI tokens this month), `max_products` (catalog items across product sources), `max_pages` (connected pages). Workspaces with no subscription are measured against the Free plan |

### GET /admin/analytics
Platform-wide (or per workspace with `?workspace_id=`). Same shape as the client analytics below, computed over all workspaces.

---

## Client endpoints — `auth:sanctum` + `role=client`
Prefix: `/api/client`. Every query is auto-scoped to the caller's `workspace_id`.
Accessing another workspace's data returns `403`. A client account without a
workspace gets `403` on all client routes.

### GET /client/billing
`200 { "plan": { "id", "name", "slug", "price_monthly", "currency", "limits" {…} }, "subscription": { "status", "starts_at", "ends_at", "trial_ends_at" } | null, "usage": [ { "metric", "label", "used", "limit", "unit", "pct", "warning", "critical" } ], "over_limit": bool, "warn_at_pct": 80, "has_overdue": bool, "overdue_invoices": [ { "number", "amount", "due_at" } ], "subscription_history": [ { "plan_name", "status", "starts_at", "ends_at" } ] }`. Usage rows carry `pct` (null when unlimited), `warning` (>=80%), `critical` (>=100%). Same usage metrics as the admin usage endpoint, scoped to the caller's workspace. Workspaces with no subscription see the Free plan. Includes top-level `"uddoktapay_enabled"`: bool (true when UddoktaPay online payment is configured).

| Method | Path | Description |
|---|---|---|
| GET | `/client/billing/payment-instructions` | `200 { "instructions": { "bkash", "nagad", "rocket", "note" } }` — where to send money (admin-configured) |
| POST | `/client/payment-claims` | "I've paid" claim. Body: `{ "invoice_id"*, "method"*: "bkash"|"nagad"|"rocket"|"cash", "trx_id"*: 6–32 alphanumerics, "sender_msisdn"?, "amount"*: >0 }` → `201 { "payment" }`. `409 { "code": "duplicate_trx_id", "message" }` when the TrxID was already submitted (checked across all workspaces). `422` when the invoice is not open |
| POST | `/client/invoices/{invoice}/pay-online` | Start an UddoktaPay online payment for one of your open invoices (10/min) → `200 { "payment_url" }` (redirect the customer there). Fulfillment happens via the webhook after server-side re-verification — the redirect alone pays nothing. `503 { "code": "uddoktapay_not_configured" }` when online pay is disabled/unconfigured; `422 { "code": "invoice_not_payable" }` when the invoice is not open; `404` for another workspace's invoice |
| GET | `/client/invoices` | Own workspace's invoices, newest first, paginated (default 25/page, `?page=&per_page=` up to 100): `200 { "invoices": [ { "id", "number", "plan", "period_start", "period_end", "amount", "currency", "status", "due_at", "issued_at", "paid_at" } ], "meta": {...}, "uddoktapay_enabled": bool }` |
| GET | `/client/receipts` | Own receipts, newest first, paginated (default 25/page, `?page=&per_page=` up to 100): `200 { "receipts": [ { "id", "number", "invoice_number", "amount", "method", "trx_id", "verified_at" } ], "meta": {...} }` |

### Billing automation
Nightly `billing:expire-subscriptions` (scheduled `dailyAt('01:00')`; requires the VPS scheduler cron `* * * * * cd /var/www/thunder-bot && php artisan schedule:run`):
- trial past `trial_ends_at` → `expired`; active past `ends_at` → `cancelled` (when `cancel_at_period_end`) else `expired`
- future-dated plan changes take effect (old rows `superseded_at`)
- dunning: invoice due +7d/+14d/+30d → reminder stages 1/2/3 + email; +30d unpaid → subscription `past_due`; +45d unpaid → `expired`
- trial ending in 3 days → `TrialEnding` email; subscription expiring in 7/3/1 days → `SubscriptionExpiring` email (notify-once guards via audit log)
- all transitions write `billing_audit_logs` entries (`actor_type: system`)
- `--dry-run` reports without writing

### GET /client/overview
Response `200`:
```json
{
  "conversations_count": 12,
  "messages_count": 148,
  "handoffs_count": 2,
  "product_source": { "id": "uuid", "name": "Demo Catalog", "type": "manual" }
}
```
`product_source` is `null` when the workspace has none configured yet.

### GET /client/product-source
The workspace's product source (first configured). `404` when none exists.
Response `200 { "product_source": { "id", "name", "type", "config", "bot_persona", "knowledge_base", "updated_at" } }`.

### PUT /client/product-source
When the new catalog's item count exceeds the plan's `max_products` limit → `422 { "message", "code": "plan_limit_exceeded", "metric": "max_products" }` (no changes saved).

| Method | Path | Description |
|---|---|---|
| GET | `/client/product-source/export` | Streamed CSV of the catalog: `id,name,price,original_price,category,stock,image_url,description` |
| POST | `/client/product-source/import` | Multipart `file` (CSV, max 5MB, max 2000 rows). Rows validated with the same catalog rules as the editor; existing `id`s are updated, missing `id`s are created → `200 { "created", "updated", "skipped", "errors": [ { "row", "error" } ] }` |
| POST | `/client/product-source/ai-import` | **AI import, step 1 (preview)** — throttle `5/min`. Multipart `file` (CSV, XLSX, XLS, DOCX, DOC, TXT; max 10MB). Spreadsheets with recognizable `name`+`price` headers parse directly; free-form text goes through the AI (temp 0.1, strict JSON, input capped at 15k chars). Nothing is created — returns `200 { "token", "rows": [validated products], "errors": [{"row","error"}], "warnings"[], "parse_mode": "direct"\|"ai", "usage": {"used","limit"}, "file_name" }`. Preview token expires after 30 min. Errors: `422` (unreadable file / AI parse failure), `429` |
| POST | `/client/product-source/ai-import/confirm` | **AI import, step 2** — JSON `{ "token", "indexes": [row indexes to import] }`. Enforces the workspace `max_products` plan limit **before** creating anything; exceeding → `422 { "code": "plan_limit_exceeded", "fits": n }` and nothing is created. Success → `200 { "created", "skipped", "usage": {"used","limit"} }`. Expired/unknown token → `410`. |
| GET | `/client/product-source/imports` | Import history for the workspace's product source → `200 { "imports": [{ "id", "file_name", "parse_mode", "rows_parsed", "rows_created", "rows_skipped", "status", "created_at" }] }` (latest 20) |
| POST | `/client/product-source/products/bulk-delete` | Body `{ "ids": ["p_..."] }` (max 2000) → `200 { "deleted": <n> }` |

Update bot behaviour + knowledge. Body (all optional):
```json
{
  "bot_persona": "You are ...",
  "knowledge_base": [ { "q": "...", "a": "..." } ],
  "config": { "...": "..." }
}
```
Response `200` with the updated `product_source` shape. (`name`/`type` are admin-managed and cannot be changed here.)

**Order fields** (`config.order_fields`): controls which customer data the AI must collect before
placing a COD order. Shape `{ "name": "required|optional", "phone": "required|optional",
"address": "required|optional" }` — missing keys default to `required`; invalid values and
all-optional configs are rejected with `422`. The AI's `create_order` tool schema and its
instruction text are built from this config on every conversation, so changes take effect
immediately without a queue restart. Dashboard: Product source page → "Order fields" card.

### Broadcasts (segmented, 24h-compliant)
`GET /api/client/broadcasts` (paginated), `POST /api/client/broadcasts`
`{name, page_id, segment, message (max 2000), scheduled_at?}`, 
`POST /api/client/broadcasts/preview` `{page_id, segment}` →
`{reachable_count}`, `GET /api/client/broadcasts/{id}`,
`POST /api/client/broadcasts/{id}/cancel`.
Segments: `all`, `engaged_7d`, `ordered`, `no_order`. Recipients are always
intersected with Meta's 24h messaging window (`last_customer_message_at >=
now - 24h`), opt-out, and human-handoff exclusions — broadcasts are compliant
by construction. `ProcessBroadcast` fans out one `SendBroadcastMessage` job
per recipient (2s stagger); each send re-checks reachability at send time.
`broadcasts` tracks `total_recipients/sent_count/failed_count`;
`broadcast_recipients` tracks per-recipient `pending/sent/failed/skipped`.
Scheduling uses delayed queue dispatch (no cron needed); cancelling a
`scheduled`/`sending` broadcast stops pending sends.

**Daily cap.** `POST /api/client/broadcasts` enforces the workspace's
`broadcast_daily_cap` setting (default 1000, 10–100000) per Page: today's
`sent` recipients on that Page are counted, and when the cap is reached the
request is blocked with `422 { "message", "code": "broadcast_cap_reached", "sent_today", "daily_cap" }`.
The error message notes that broadcasts only reach customers inside Meta's
24-hour messaging window — the cap counts messages actually sent.

### AI usage analytics (per-client token & cost)
`GET /api/client/analytics/usage?range=30` — workspace-scoped token analytics
for the caller's own workspace. Every AI call (chat replies, photo matching,
summaries, memory extraction) logs prompt/completion tokens + estimated USD
cost (from `messenger.ai_pricing`, per 1M tokens) into `ai_usage_logs`.
Returns `totals` (prompt/completion/total tokens, estimated_cost_usd, ai_calls,
conversations, messages in/out, **cost_per_conversation_usd**,
tokens_per_conversation, cost_per_message_usd), `per_day` (tokens/cost/
conversations), `by_model`, `by_kind` (chat/vision/summary/memory), and
`top_conversations` (top 10 chats by token spend). Admin:
`GET /api/admin/analytics/usage` (optional `workspace_id`, else platform-wide).
Costs are estimates — the AI gateway may bill differently.
### In-dashboard AI support agent
`POST /api/client/support-agent/chat` (throttled 30/min) — `{message,
history?[]}` → `{reply}`. A per-client help copilot: answers how-to questions
from a curated Thunder Bot knowledge base plus the caller's own workspace
context (pages, catalog size, 30-day stats, AI usage — never secrets).
Workspace-scoped; usage is logged as `ai_usage_logs` kind `support`.
### Automations (keyword triggers + drip sequences)
`GET|POST /api/client/automations/triggers`, `PATCH|DELETE
/api/client/automations/triggers/{id}` — `{keyword, match_type
(contains|exact), response_text?, drip_sequence_id?, skip_ai, is_active,
priority}`. `GET|POST /api/client/automations/sequences`,
`PATCH|DELETE /api/client/automations/sequences/{id}` — `{name,
cancel_on_reply, is_active, steps: [{delay_minutes, message}]}`.
On an inbound customer message (after opt-out checks, before the AI reply),
active triggers are matched case-insensitively (Unicode-aware), highest
priority first: the instant `response_text` is sent and/or the conversation
is enrolled in the drip sequence (idempotent per sequence+conversation).
`skip_ai` (default true) decides whether the AI also replies. `SendDripStep`
sends one step then chains the next via delayed dispatch (no cron needed);
every step re-checks opt-out, human-handoff, and Meta's 24h window at send
time — a lapsed window ends the enrollment quietly. A fresh customer reply
cancels active enrollments whose sequence has `cancel_on_reply` (default
true). `drip_enrollments` tracks `active/completed/cancelled` per
sequence+conversation.
`GET /api/client/automations/comment-dms` — read-only activity log for the
comment-to-DM automation (workspace-scoped, 20/page, newest first).
Query: `status=sent|skipped`, `reason=<skip_reason>` (e.g. `disabled`,
`no_keyword`, `rate_limited`, `send_failed`). Each row: `commenter_name`,
`post_id`, `matched_keyword`, `message_sent`, `skip_reason`, `created_at`.

### Coupons
`GET /api/client/coupons` (50/page) — list workspace coupons: `code`,
`type` (`percent`|`fixed`), `value`, `min_order_amount`, `max_uses`,
`used_count`, `per_customer_limit`, `starts_at`, `ends_at`, `is_active`.
`POST /api/client/coupons` — create (`code` unique per workspace, auto-uppercased;
`type`, `value`; percent ≤ 100). `PUT /api/client/coupons/{id}`, `DELETE
/api/client/coupons/{id}` (both 404 outside the workspace).
`GET /api/client/coupons/{id}/redemptions` (50/page) — who used it:
`customer_phone`, `amount_discounted`, `order_id`, `created_at`.
Chat: the AI sees active coupons (`=== ACTIVE COUPONS ===` prompt layer) and
has a `validate_coupon` tool; `create_order`/`create_cod_order` accept
`coupon_code` — an invalid code fails the order loudly so the AI can explain why.

### Abandoned carts
`GET /api/client/carts` (filter by status; stats: abandoned/recovered/ordered +
recovery rate), `POST /api/client/carts/{id}/remind`. Product views
(`get_product` tool) build a per-conversation `cart_sessions` row (items,
partial customer info); a completed order closes it as ordered/recovered.
`CheckCartAbandonment` (every cart touch schedules its own idempotent 60m
check) marks idle sessions abandoned and fires `SendCartReminder` (first at abandonment,
second ~20h later, max 2) with broadcast-grade guardrails (opt-out, human
handoff, Meta 24h window). Custom message template via
`cart_recovery_enabled` / `cart_recovery_message` settings (`{items}`
placeholder). Dashboard: `/client/carts` (stats, table, manual remind,
settings).

### Image-based product matching
A customer photo (`message.attachments[].type === 'image'`) is downloaded to
`storage/app/public/chat-images/{workspace}/`, recorded on the inbound message
payload (`image_url`, rendered in the dashboard thread), and matched by the
`MatchProductImage` job via `ProductImageMatcher`: vision
(`AI_VISION_MODEL`, default `auto/best-vision`) describes the product →
catalog text search → 0/1/N candidates → vision disambiguates when N > 1.
Match states: `pending` / `matched` / `no_match` / `failed`
(`product_image_matches`). On match the bot replies with product name + price,
feeds `CartTracker` (abandoned-cart can follow up), and records an outbound
message; on no-match/failure it replies gracefully. Guardrails: opted-out and
human-handoff conversations are suppressed. Conversation `show` now includes
`image_url` per message.

### Unified inbox (Messenger + Instagram DM groundwork)
Conversations are channel-aware (`conversations.channel`: `messenger` |
`instagram`; unique on `page_id, psid, channel`). Instagram DM webhooks
(`object: instagram`, entry id = linked IG business account id in
`pages.instagram_id`) are accepted by the same webhook endpoint and routed
through the same `ProcessMessengerEvent` pipeline; the controller tags the
payload channel (`_channel`) and resolves the page via `instagram_id`.
`MessengerClient::send()` transmits through the IG business-account node
(`/{ig_id}/messages`) for Instagram conversations and the Page node otherwise.
The AI system prompt notes the channel (Instagram DMs get shorter,
mobile-friendly replies). Client API: `GET /api/client/conversations`
includes `channel` and accepts `?channel=messenger|instagram`. Dashboard
`/client/conversations` has channel badges + All/Messenger/Instagram filter
tabs.
Out of scope (external prerequisites): WhatsApp needs a BSP (business service
provider) approval + number onboarding; the mobile app (push notifications,
reply-from-phone) is a separate build.

### Payments (bKash / Nagad / Rocket)
`GET|POST /api/client/payment-methods`, `DELETE /api/client/payment-methods/{id}`
(BD mobile-number validated). `POST /api/client/orders/{order}/payment-request`
`{amount, provider?, expires_hours?}` creates an advance request and returns a
signed public pay link (`/pay/{token}`) + instruction text; one open request
per order. `GET /api/client/payment-requests`, `POST .../verify`,
`POST .../cancel`. Public (throttled, no auth): `GET /api/pay/{token}`
(instruction view), `POST /api/pay/{token}/confirm {trx_id}` → `verifying`.
Orders carry `advance_amount` / `advance_status` (none|pending|verifying|paid).
AI: `request_advance_payment` tool, MFS numbers in context, bare-TrxID
messages auto-attach to the conversation's open request. Dashboard:
`/client/payments` (numbers CRUD, requests, verify/cancel, copy link),
advance section in the order modal, public `/pay/[token]` page.

### Couriers (Steadfast / RedX / Pathao)
`GET /api/client/couriers/catalog` (provider + field metadata with hints),
`GET|POST /api/client/couriers`, `DELETE /api/client/couriers/{id}`.
Credentials are stored encrypted (`CourierConfig`, never returned by the
API); `is_default` picks the provider used when none is specified.
`POST /api/client/couriers/test` `{provider}` verifies credentials against
the live API without booking (Steadfast reads `/get_balance`, RedX lists
pickup stores, Pathao issues a token and lists stores).
`GET /api/client/couriers/{provider}/lookup?type=areas|pickup_stores|stores|cities|zones&parent_id=`
returns normalized `{id,label}` picker items for settings (RedX areas /
pickup stores, Pathao stores / cities / zones).
`POST /api/client/orders/{order}/ship` `{provider?}` books a shipment
through the unified `CourierAdapter` interface and stores
`courier_provider/tracking_id/status/booked_at/meta` on the order; booking
is idempotent per order. Adapters follow the official provider docs:
Steadfast `Api-Key` + `Secret-Key` → `POST /create_order` (official
optional fields: `delivery_type`, `alternative_phone`, `recipient_email`,
`item_description`, `total_lot`; phone normalized to 11-digit `01…`);
RedX `API-ACCESS-TOKEN: Bearer <redacted> → `POST /v1/parcel` (official fields
incl. `value`, `is_closed_box`, weight in grams); Pathao OAuth password
grant via **JSON** `POST /aladdin/api/v1/issue-token` (token cached 5 days,
renewed with `refresh_token`) → `POST /aladdin/api/v1/orders` (no
`sender_*` fields — not in the official API; `recipient_city/zone/area`
omitted unless set so Pathao auto-detects; weight clamped 0.5–10 kg;
address padded to the official 10-char minimum; `delivery_fee` captured).
`GET /api/client/orders/{order}/tracking` refreshes the live status.
`POST /api/client/orders/{order}/cancel-shipment` `{reason?}` cancels via
the official API (Steadfast `POST /return-request/store`, RedX
`PUT /parcels`; Pathao exposes no cancel endpoint → clear error).
`POST /api/client/orders/{order}/estimate-shipment` `{provider?}` returns
the delivery charge without booking (Pathao official `price-plan`, RedX
official `charge_calculator`; Steadfast has no charge API).
Dashboard: `/client/couriers` (connect cards with test-connection +
area/store pickers) and a courier section in the order detail modal
(book / cancel / live status).

### Comment-to-DM automation
Page `feed` webhooks (post comments) are handled by `ProcessCommentEvent`.
When a comment contains a trigger keyword, the Page sends the commenter a
private Messenger reply (`/{comment-id}/private_replies`).
Workspace settings (`PUT /api/client/settings`, all optional):
`comment_dm_enabled` (bool, default false), `comment_dm_keywords` (CSV,
default "price,pp,দাম"), `comment_dm_message` (max 1000; default template when
empty), `comment_dm_hide_comment` (bool, default false).
Guardrails: keyword match only (Unicode-safe), one DM per commenter per 24h
per workspace, idempotent per `comment_id`, the Page's own comments ignored,
and `comment_dm_logs` records every decision (`message_sent` /
`skip_reason`: disabled, no_keyword, rate_limited, send_failed). Requires the
`pages_manage_posts` permission on the Page token; the app subscribes to the
`feed` webhook field (`messages,messaging_postbacks,feed`).

### Ad-context awareness (referrals)
Messenger `messaging_referrals` events (m.me `?ref=...` links, ad clicks) and
postbacks carrying a `referral` block are captured on the conversation:
`referral_ref` (the ref param, e.g. campaign id) and `referral_source`
(e.g. `ADS`, `SHORTLINK`). First ref wins — the conversation keeps its
original arrival source. A pure referral event creates/touches the conversation
but never triggers an AI reply.
`GET /api/client/conversations/{id}` exposes `referral_ref` /
`referral_source`. When set, the AI system prompt gains an
`=== ARRIVAL CONTEXT ===` layer ("The customer arrived via a Facebook/Instagram
ad (ref: …)") so "what's the price of this?" resolves against the advertised
item. Merchants can pin a ref to a concrete product via the workspace setting
`ad_ref_product_map` (`PUT /api/client/settings`, JSON object string, e.g.
`{"eid-sale": "Demo Backpack"}`; must be a valid JSON object when non-empty,
empty clears it; also exposed on `GET /api/client/settings`). Lookup is
case-insensitive. When the ref resolves to a catalog product, the arrival layer
names it with its price; otherwise the AI falls back to matching the ref
against catalog names. Dashboard: Settings → "Ad to product mapping" card.

### GET /client/conversations
Paginated (default 25/page, `?page=&per_page=` up to 100), newest first, only this workspace's conversations.
Query: `?search=` matches the PSID or any message text in the thread; `?status=open|closed`
(`open` = bot is handling, `closed` = handed off to a human); `?channel=messenger|instagram`.
Each item: `{ "id", "psid", "status": "bot|human", "opted_out", "page": { "id", "name" }, "last_message": { "direction", "body", "created_at" } | null, "last_message_at" }`.

### GET /client/conversations/{conversation}
`200 { "conversation": { "id", "psid", "status", "opted_out", "page": { "id", "name" }, "customer_profile", "messages": [ { "id", "direction", "sender": "bot|page|user", "body", "created_at" } ] } }`.
Returns `403` when the conversation belongs to another workspace.

### PUT /client/conversations/{conversation}
Opt a conversation in/out manually. Body: `{ "opted_out": true|false }` → `200 { "opted_out": true }`.

### POST /client/conversations/{conversation}/reply
Same contract as the admin reply above (24h/opt-out suppression aware):
`200 { "message": {...} }` when sent, `200 { "message": null, "suppressed": "opted_out"|"outside_24h_window" }` when suppressed, `502` on Meta failure.

### GET /client/handoffs
The workspace's own conversations with `status: "human"` (handed off to a
human agent), newest first, paginated (default 25/page, `?page=&per_page=` up to 100). `200`:
```json
{ "data": [ { "id": "...", "psid": "...", "page_name": "...", "status": "human", "handoff_notes": "...", "last_message_at": "...", "message_count": 3 } ], "meta": { "current_page": 1, "last_page": 1, "per_page": 25, "total": 1 } }
```
(Shape changed from `{ "handoffs": [...] }` to the standard `data`/`meta` pagination shape.)

### POST /client/handoffs/bulk-resolve
Body: `{ "ids": ["<conversation-uuid>", ...] }` (max 500) → hands the threads back to the bot → `200 { "resolved": <n> }` (only this workspace's `human`-status threads count).

### Page connection (Meta OAuth)

| Method | Path | Description |
|---|---|---|
| GET | `/client/pages` | This workspace's connected Pages (paginated, default 25/page, `?per_page=` up to 100): `{ "pages": [ { "id", "page_id", "name", "bot_enabled", "webhook_subscribed", "created_at" } ], "meta": {...} }` |
| POST | `/client/pages/connect` | Step 1: returns `200 { "url" }` — open this Meta OAuth URL for the client (scopes: `pages_messaging,pages_manage_metadata,pages_read_engagement`) |
| POST | `/client/pages` | Step 2: finalize. Body: `{ "page_id", "connect_token" }` (the token from the `?connect=` redirect). Server fetches the Page token, subscribes webhooks, pushes a default Get Started + ice breakers + persistent menu, stores the long-lived user token → `201` (`200` when reconnecting) `{ "page", "webhook_subscribed": true, "connected_at" }`. The token is single-use (`410` when expired/reused) | Connecting a new page beyond the plan's `max_pages` limit → `422 { "message", "code": "plan_limit_exceeded", "metric": "max_pages" }`.
| PUT | `/client/pages/{page}` | Body: `{ "bot_enabled": true|false }` → `200 { "page" }` |
| DELETE | `/client/pages/{page}` | Disconnect (best-effort Meta unsubscribe) → `204` |
| GET | `/client/pages/{page}/profile` | Read the Page's Messenger profile from Meta → `200 { "profile": { "ice_breakers": [ { "question", "payload" } ], "get_started": true, "persistent_menu": [ { "title", "payload" } ] } }` |
| PUT | `/client/pages/{page}/profile` | Push profile to Meta. Body: `{ "ice_breakers": [ { "question" (max 80), "payload" } ] (max 4), "persistent_menu": [ { "title" (max 30), "payload" } ] (max 3) }` → `200 { "ok": true }` (`502` when Meta rejects) |
| POST | `/client/pages/{page}/repair-webhook` | Re-run the webhook subscription (`subscribed_apps`: messages, messaging_postbacks, feed) — repairs a dropped subscription → `200 { "ok": true|false, "detail": "...", "webhook_subscribed": bool }` |

OAuth callback (`GET /api/client/pages/callback`, public) and the pending picker
(`GET /api/client/pages/pending?connect_token=`, public) are part of the connect
flow — the dashboard only needs the `?connect=` redirect target. Failed/cancelled
authorizations redirect to `/client/pages?connect_error=<reason>`.

### Orders

| Method | Path | Description |
|---|---|---|
| GET | `/client/orders` | Paginated (default 25/page, `?page=&per_page=` up to 100), newest first. Filters: `?status=`, `?search=` (order number, customer name, phone) |
| GET | `/client/orders/export` | Streamed CSV honoring the same filters (throttled 10/min, isolated `export` bucket; formula-injection sanitized) |
| GET | `/client/orders/{order}` | `200 { "order" }` (order shape above) |
| PUT | `/client/orders/{order}` | Update `status` → `200 { "order" }` |

Admin mirrors this: `GET /api/admin/orders` (adds `?workspace_id=`), `GET /api/admin/orders/export` (CSV + `Workspace` column, throttled 10/min), `PUT /api/admin/orders/{order}`.

### POST /client/playground/chat
Zero-persistence sandbox: previews the bot's reply for the current
catalog/persona/FAQ state. Nothing is stored, nothing is sent to Messenger.
Body:
```json
{ "message": "Do you have red watches?", "history": [ { "role": "user|assistant", "content": "..." } ] }
```
(`history` optional, max 20 turns.)
Response `200`:
```json
{ "reply": "Yes! ...", "tool_calls": ["search_products"] }
```
`422` only when the workspace has no product source at all — a connected Facebook Page is NOT required. Note: this endpoint marks the workspace's
`playground_tested_at` setting (used by the onboarding checklist).

### Settings

| Method | Path | Description |
|---|---|---|
| GET | `/client/settings` | `200 { "settings": { "business_name": "..."|null, "handoff_notification_email": "..."|null } }` |
| PUT | `/client/settings` | Update either field (nullable; email must be valid) → `200 { "settings" }` |
| POST | `/client/settings/telegram-test` | Send a test Telegram message → `200 { "ok": true }`, `422` when Telegram not configured |

**Telegram notifications.** `PUT /client/settings` also accepts `telegram_bot_token` (stored
encrypted, returned only as `telegram_bot_token_set: true/false` — the raw token is never
exposed), `telegram_chat_id`, `telegram_notify_orders` (bool, default true) and
`telegram_notify_ai_failures` (bool, default true). When configured, the store owner gets a
Telegram message on every new COD order and on AI pipeline failures. All sends are
best-effort and never break the Messenger pipeline. Dashboard: Settings → "Telegram
notifications" card with a test-message button.

`business_name` is available for default profile/message templates; `handoff_notification_email`
receives new-order emails when set.

**Handoff notifications.** When the AI flags `handoff_to_human`, the store team is notified
(best-effort, never fatal to the handoff): an email to `handoff_notification_email` when
`handoff_notify_email` is true (default true), and a Telegram message via the workspace's
configured bot when `handoff_notify_telegram` is true (default true).

**AI behaviour.** `PUT /client/settings` also accepts `reply_delay_seconds` (int 0–300,
default 0) and `human_pause_minutes` (int 0–1440, default 30). `reply_delay_seconds`
delays the AI's reply to a customer message by that many seconds (echoes and receipts are
never delayed), giving the human team a window to jump in first. `human_pause_minutes`
controls human-takeover detection: when someone from the team replies in the Page inbox,
the echo webhook is matched against the bot's stored outbound message IDs — an echo with
an unknown ID means a human wrote it, so the AI stays silent for that many minutes
(`conversations.human_active_until`). The human's message is stored in the thread as a
`human` sender message. Dashboard: Settings → "AI behaviour" card.

**Messaging copy.** `welcome_message` (max 500, nullable) replaces the hardcoded Get Started
greeting; `fallback_message` (max 500, nullable) replaces the generic "I'm having trouble"
reply when the brain produces no text. Empty = current defaults.

**AI tuning.** `ai_temperature` (0–2, default 0.4) and `ai_max_tokens` (100–4000, default 800)
override the chat provider's sampling per workspace; `vision_temperature` (0–2, default 0.2)
and `vision_max_tokens` (100–2000, default 400) do the same for product-image matching.

**Off-hours & holiday.** `off_hours_mode`: `disabled` (default) | `pause` | `away_message`.
`business_hours` is free text for the business profile, but when it parses as a weekly
schedule JSON object it also drives the off-hours check:
`{"mon":[["09:00","18:00"]],"tue":[["09:00","18:00"]],...,"sun":[]}` (a day with no entry =
closed). Times are evaluated in `timezone` (default `Asia/Dhaka`). Behaviour: `holiday_mode`
(true) → the bot sends `holiday_message` (or a default) and skips the AI; otherwise, during
off-hours `pause` → no auto-reply at all (logged), `away_message` → sends `away_message`
(or a default) and skips the AI. Unparseable `business_hours` or timezone = fail open
(the bot replies normally).

**Notifications & digest.** `notify_new_order`, `notify_payment_request`,
`notify_subscription_warnings` (bool, default true); `digest_enabled` (bool, default false),
`digest_frequency` (`daily`|`weekly`, default `daily`).

**Cart recovery tuning.** `cart_idle_minutes` (5–1440, default 60),
`cart_max_reminders` (0–5, default 2), `cart_reminder_delay_hours` (1–72, default 20) —
drive the abandoned-cart pipeline instead of the old hardcoded 60/2/20.

**Broadcasts.** `broadcast_daily_cap` (10–100000, default 1000) — per-Page daily send cap
enforced at broadcast creation (see Broadcasts).

### Unanswered questions

| Method | Path | Description |
|---|---|---|
| GET | `/client/unanswered` | Paginated (default 20/page, `?page=&per_page=` up to 100): `[ { "id", "question", "conversation_id", "created_at", "resolved": false } ]` |
| POST | `/client/unanswered/{unanswered}/resolve` | Mark resolved → `200 { "ok": true }` |
| POST | `/client/unanswered/bulk-resolve` | Body `{ "ids": [...] }` (max 500) → `200 { "resolved": <n> }` |
| POST | `/client/unanswered/{unanswered}/promote-faq` | Body `{ "answer" }` → appends `{question, answer}` to the workspace product source's knowledge base (canonical shape) and resolves the question → `200 { "ok": true, "faq": {...} }`; `422 { "code": "no_product_source" }` when the workspace has no product source |

The bot flags a question here (via its `flag_unanswered` tool) when it cannot
answer from the catalog, persona or knowledge base.

### GET /client/analytics
Query: `?range=` days (default 30, max 90). Response `200`:
```json
{
  "range_days": 7,
  "messages_per_day": [ { "date": "2026-09-25", "inbound": 12, "outbound": 10 } ],
  "totals": {
    "conversations": 4, "messages_in": 40, "messages_out": 36,
    "handoffs": 1, "handoff_rate": 0.25,
    "orders": 3, "orders_total": 4500.0
  },
  "median_first_response_seconds": 42.0,
  "orders_per_day": [ { "date": "2026-09-25", "orders": 2, "revenue": 3000.0 } ],
  "funnel": {
    "started": 10, "engaged": 8, "ordered": 3, "no_reply": 2,
    "reply_rate": 0.8, "conversion_rate": 0.3
  },
  "attribution": {
    "attributed_orders": 3, "attributed_revenue": 4500.0,
    "unattributed_orders": 0, "avg_order_value": 1500.0
  },
  "ai_vs_human": {
    "ai_only_conversations": 7, "human_touched_conversations": 3,
    "ai_orders": 2, "ai_revenue": 3000.0,
    "human_orders": 1, "human_revenue": 1500.0
  }
}
```
`median_first_response_seconds` is `null` when there is no inbound→outbound pair yet.

### Client settings — business profile (new)
`PUT /api/client/settings` also accepts (all nullable strings):
`business_phone` (max 32), `business_address` (max 500), `business_website`
(max 255), `business_hours` (max 255), `delivery_policy` (max 1000),
`payment_methods` (max 500, e.g. "bKash, Nagad, COD"). Returned by
`GET /api/client/settings`. Set fields are injected into the AI system prompt
as a `=== BUSINESS PROFILE ===` layer so the bot answers location / hours /
delivery / payment questions from the merchant's own details instead of
guessing; the section is omitted when every field is empty.
Sales attribution: `funnel` tracks chats started → got a reply → placed an order
(`conversion_rate` = ordered / started). `attribution` links orders back to their
chat via `orders.conversation_id` (manual orders count as unattributed).
`ai_vs_human` splits chats/orders/revenue: a chat counts as human-touched when a
human admin replied, its status is `human`, or it has handoff notes.

### GET /client/onboarding
`200`:
```json
{
  "steps": [
    { "key": "ai_gateway", "label": "AI gateway online", "done": true },
    { "key": "connect_page", "label": "Connect your Facebook Page", "done": true },
    { "key": "add_products", "label": "Add products to your catalog", "done": true },
    { "key": "persona_faq", "label": "Set a bot persona or add FAQs", "done": false },
    { "key": "playground", "label": "Test the bot in the playground", "done": false },
    { "key": "go_live", "label": "Enable the bot on your Page", "done": true }
  ],
  "completed": 4, "total": 6
}
```
`ai_gateway` is a live probe: the server GETs the gateway's `/models` endpoint
(5s timeout). It reflects whether the bot's brain is reachable right now — it
never throws; a slow or dead gateway just marks the step incomplete.

### PUT /client/product-source — validation rules (updated)
- `config.catalog[]`: each item needs `name` (max 255) and `price` (numeric ≥ 0);
  optional `original_price`, `image_url` (valid URL), `stock` (int ≥ 0). Missing
  `id` is auto-generated (`p_…`). Extra keys (`description`, `category`, `brand`,
  `images`, `url`, `currency`) are preserved. Invalid items → `422`.
- `knowledge_base[]`: each entry needs `question` + `answer`; the legacy
  `{ "q", "a" }` shape is accepted and normalized. Partial updates never wipe
  entries or config keys that weren't sent.

---

## Throttles
- `POST /login`: 5/min per IP.
- `POST /webhooks/messenger`: 120/min per IP.
- `POST /webhooks/uddoktapay`: 120/min per IP.
- `POST /client/invoices/{invoice}/pay-online`: 10/min per user.
- `POST /admin/uddoktapay/test-connection`: 10/min per user.
- All authenticated `/api` routes: 60/min per user.
- OAuth `GET /client/pages/callback`: 30/min; `GET /client/pages/pending`: 60/min.

## Webhooks (Meta → Thunder Bot)
`POST /webhooks/messenger` verifies the `X-Hub-Signature-256` HMAC, deduplicates
by event key and dispatches `ProcessMessengerEvent`. A redelivered payload
returns `200 { "status": "EVENT_DUPLICATE" }` instead of being processed twice.

### UddoktaPay payment webhook
`POST /webhooks/uddoktapay` (120/min) receives UddoktaPay payment notifications. Authenticity: UddoktaPay echoes the `RT-UDDOKTAPAY-API-KEY` header back — it is compared with `hash_equals` against the stored key (`401` on mismatch); there is no HMAC. The invoice is matched by `invoices.uddoktapay_invoice_id` = payload `invoice_id`, falling back to payload `metadata.invoice_id` (our invoice UUID). Every delivery is re-verified server-side via `verify-payment` before fulfillment — the redirect/webhook payload alone is never trusted. `COMPLETED` → the shared atomic fulfillment (invoice `paid`, receipt `REC-YYYY-xxxx`, subscription activated/extended, audit entry, client notification), idempotent across double delivery (exactly one receipt); anything else → acknowledged with no fulfillment. Always returns `200 { "ok": true }` on the happy path (`503` when UddoktaPay is not configured, `401` on bad key).

### Opt-out behaviour (bot-side, automatic)
Customers can text `stop` / `unsubscribe` / `cancel` (or Bengali `বন্ধ করুন` /
`বন্ধ করো` / `বন্ধ`) to opt out, `start` / `শুরু করুন` / `শুরু` to opt back in.
Opted-out conversations receive exactly one confirmation message and then stay
silent; the `opted_out` flag is visible on conversation payloads and can be
toggled via `PUT /client/conversations/{conversation}`.

### 24h messaging window (automatic)
The bot never sends outside Meta's 24-hour messaging window: sends are
suppressed when the customer's last message is older than 24h (`suppressed:
"outside_24h_window"`). Manual replies from the dashboard UI should surface
this state instead of failing.

### Handover protocol (Meta → Thunder Bot, automatic)
When a human takes over a thread in the Page inbox, the bot pauses itself via
Meta's handover protocol — no dashboard action needed:

- `take_thread_control` event → conversation `status` becomes `human`; the bot stays silent.
- `pass_thread_control` event (agent marked Done in the inbox) → `status` returns to `bot`.
- `request_thread_control` → logged for visibility.
- `standby` channel: while a human owns the thread, customer messages and the
  agent's inbox replies are recorded (so the dashboard thread stays complete)
  but the bot **never replies** from standby.

Conversely, when the AI itself hands off (`handoff_to_human` tool), the server
calls Meta's `pass_thread_control` so the thread lands in the Page inbox for
an agent to pick up. The bot's own message echoes (`is_echo`, or `sender` =
the Page) are ignored before any DB write.

## AI brain (OmniRoute gateway)

The bot's replies are generated through Boss's OmniRoute gateway — an
OpenAI-compatible chat-completions API — not OpenRouter directly.

| Config key | Env var | Live value |
|---|---|---|
| `messenger.ai_base_url` | `AI_BASE_URL` | `http://127.0.0.1:20128/v1` (OmniRoute, PM2-managed on the VPS) |
| `messenger.ai_model` | `AI_MODEL` | `auto/best-chat` |
| `messenger.ai_key` | `AI_API_KEY` | the `thunder-bot` OmniRoute client key (vault `thunderbot-omniroute.env`, never in responses) |

`ChatCompletionsProvider` sends the OpenRouter-only headers (`HTTP-Referer`,
`X-Title`) solely when the base URL is an `openrouter.ai` host. HTTP timeout is
90s; the queue job allows 150s (OmniRoute can spike past 45s).

What the brain sends (Messenger Send API): plain text (chunked at 2000 chars,
optional quick replies), product carousels (generic template, auto-sent after
`search_products`), order receipts (receipt template after `create_order`,
BDT-normalized), and typing indicators before the AI call. Every send respects
the 24h-window and opt-out gates.

## Error shapes
- `401` unauthenticated: `{ "message": "Unauthenticated." }`
- `403` forbidden: `{ "message": "Forbidden..." }`
- `404`: `{ "message": "..." }`
- `429` rate limited: `{ "message": "Too Many Requests." }` (with `Retry-After` header in seconds)
- `422` validation: `{ "message": "The ... field ...", "errors": { "field": ["..."] } }`

## Health
`GET /api/health` — public, throttled 60/min. `200 { "status": "ok", "version": "1.0.0", "db": "ok", "queue_pending": 0, "queue_failed": 0 }`.
If the database is unreachable it returns `503 { "status": "degraded", ... }` instead of a 500 — treat `status != "ok"` as an alert condition.

## Rate limiting
Per-minute limits (Laravel `throttle`; exceeding them returns `429` + `Retry-After` header):

| Endpoint | Limit | Bucket |
|---|---|---|
| `POST /api/login` | 5/min | shared guest bucket |
| `POST /api/auth/password` | 5/min | `password-change` (isolated) |
| `POST /api/auth/forgot-password` | 5/min | shared guest bucket |
| `POST /api/auth/reset-password` | 5/min | `password-reset` (isolated) |
| `POST /api/auth/2fa/verify` | 5/min | shared guest bucket |
| `POST /api/auth/tokens` (create) | 10/min | `personal-tokens` (isolated) |
| `GET /api/client/orders/export`, `GET /api/admin/orders/export` | 10/min | `export` (isolated) |
| `POST /api/client/product-source/import` | 10/min | `catalog-import` (isolated) |
| `POST /api/client/product-source/ai-import` | 5/min | `ai-import` (isolated) |
| `POST /api/client/product-source/ai-import/confirm` | 10/min | `ai-import-confirm` (isolated) |
| `POST /api/client/playground/chat` | 30/min | `playground` (isolated) |
| `POST /api/client/support-agent/chat` | 30/min | `support-agent` (isolated) |
| `POST /api/client/broadcasts/preview` | 30/min | `broadcast-preview` (isolated) |
| `POST /api/client/broadcasts` | 10/min | `broadcasts` (isolated) |
| `POST /api/client/conversations/{conversation}/reply` | 30/min | `conversation-reply` (isolated) |
| `POST /api/client/payment-claims` | 10/min | `payment-claim` (isolated) |
| `POST /api/client/couriers/test` | 10/min | `courier-test` (isolated) |
| `GET /api/health` | 60/min | shared guest bucket |
| `GET /webhooks/messenger` (verify handshake) | 60/min | shared guest bucket |
| `POST /webhooks/messenger` | 120/min | shared guest bucket |
| `POST /webhooks/uddoktapay` | 120/min | shared guest bucket |
| `POST /api/client/invoices/{invoice}/pay-online` | 10/min | `pay-online` (isolated) |
| `POST /api/admin/uddoktapay/test-connection` | 10/min | `uddoktapay-test` (isolated) |
| `GET /api/client/pages/callback` (OAuth) | 30/min | shared guest bucket |
| `POST /api/mcp` | 60/min | `mcp` (isolated) |
| All other authenticated `/api/*` | 60/min | shared per-user bucket |

Named buckets are per-user (authenticated) or per-IP (guest) and are
independent of the shared buckets — e.g. burning the 10/min `pay-online`
budget does not consume the 60/min shared budget.
`GET /api/health` — public. `200 { "status": "ok", "version": "1.0.0", "db": "ok", "queue_pending": 0, "queue_failed": 0 }`.

## Notes for the UI
- Store the token from `/login` (e.g. localStorage) and send it as a Bearer token.
- Tokens expire per the `token_lifetime_days` platform setting (default 90 days) after issue (Sanctum `expires_at`); `/logout` revokes the current one. Personal API tokens default to the same setting when `expires_in_days` is omitted (max 365).
- Ability gates: `/api/admin/*` and `/api/client/*` require a full-access token (`*` ability). Tokens minted with restricted abilities (`mcp:read` / `mcp:write`) work only on `POST /api/mcp` — they get `403` on dashboard routes even when the owner has the right role.
- Route by role after login: `admin` → admin panel, `client` → client panel.
- IDs are UUID strings — treat them as opaque.
- `has_token` tells the UI whether a Page already has a token stored (re-entering `page_token` rotates it).
- **Pagination:** every index endpoint accepts `?page=&per_page=` (max 100). Defaults vary per endpoint (15–50, noted above). Endpoints that historically returned a raw Laravel paginator keep that shape (`data`, `current_page`, `last_page`, `per_page`, `total` at top level); newer ones wrap it as `{ "data": [...], "meta": { "current_page", "last_page", "per_page", "total" } }`.

## MCP server (Phase 2 — read + write)

**Public endpoint:** `POST https://bot.thundernexus.com/mcp` (documented URL; nginx passes directly to Laravel via FastCGI). `POST /api/mcp` is an alias.

Speaks JSON-RPC 2.0 (Streamable HTTP transport). Auth: `Authorization: Bearer <personal-api-token>` + `auth:sanctum`, `throttle:60,1,mcp` (isolated bucket), `mcp` middleware (token needs the `mcp:read` ability or `*`; `role=client` only — admin tokens are rejected with `mcp_client_only`).

Methods: `initialize`, `notifications/initialized` (→ `202`), `ping`, `tools/list`, `tools/call`.

### Tools (all read-only, workspace-scoped from the token)

| Tool | Description | Key inputs |
|---|---|---|
| `search_products` | Full-text catalog search | `query`*, `limit` (1–10, default 10) |
| `get_product` | Product detail | `product_id`* |
| `list_orders` | Orders, newest first | `status`, `search`, `page`, `per_page` (max 100) |
| `get_order` | Order with items + courier fields | `order_id`* |
| `sales_analytics` | Revenue/funnel for N days | `range_days` (1–90, default 30) |
| `list_conversations` | Conversations, newest first | `search`, `status` (`open`/`closed`), `channel`, `page`, `per_page` |
| `get_conversation` | Full thread with messages | `conversation_id`* |
| `billing_status` | Plan, subscription, usage meters, overdue invoices | — |
| `list_invoices` | Invoices, newest first | `page`, `per_page` |
| `list_coupons` | Coupons with usage counts | `active_only` (default true), `page`, `per_page` |
| `thunderbot_help` | Capability summary + docs URL | — |

`tools/call` returns `{ "content": [{"type":"text","text": ...}], "structuredContent": {...} }`.

### Error mapping (JSON-RPC code → meaning; `data.rest_code` always carries the HTTP status)

| Code | Meaning |
|---|---|
| `-32600` | Invalid Request (not JSON-RPC 2.0) |
| `-32601` | Method / tool not found |
| `-32602` | Invalid params (field errors in `data.errors`) |
| `-32603` | Internal error |
| `-32001` | Unauthenticated (bad/missing token — plain HTTP `401` at the transport layer) |
| `-32003` | Forbidden (`mcp_ability_required` / `mcp_client_only` — HTTP `403` at the transport layer) |
| `-32004` | Not found (incl. cross-workspace resources — HTTP `404` semantics) |
| `-32029` | Rate limited (throttle `60/min` per token — plain HTTP `429` at the transport layer) |

Every `tools/call` is audited to `mcp_tool_calls` (token, user, workspace, tool, args, duration, status, error, ip); rows are pruned after 90 days by `mcp:prune-tool-calls` (daily 02:00).

Public docs: `/docs/mcp`.

---

## Mail deliverability
Outbound mail (password-reset links, handoff notifications, order alerts, billing notifications)
is implemented via Laravel's mailer and follows the existing `Mail::to(...)->send(new Mailable)`
pattern with text blade views. **The production `.env` currently sets `MAIL_MAILER=log`, so
mails are only written to the Laravel log — they are NOT delivered.** To actually deliver,
configure a real mailer (SMTP/sendmail) and `MAIL_FROM_ADDRESS`/`MAIL_FROM_NAME` on the VPS.

## Artisan operations

`php artisan thunderbot:messenger-profile {page} [options]` — read or configure a Page's Messenger profile (Get Started button, ice breakers, persistent menu). `{page}` accepts the Page DB UUID or the Meta page_id.

- `--show` — display the current profile (default when no change flags are given)
- `--defaults` — push the default Thunder Bot profile: ice breakers `Shop products → browse`, `Track my order → track_order`, `Talk to a human → human_handoff` + persistent menu `Shop → browse`, `Track order → track_order`, `Talk to human → human_handoff`
- `--ice-breakers='[...]'` — custom ice breaker questions as JSON, e.g. `[{"question":"Shop products","payload":"browse"}]` (max 4)
- `--menu='[{"title":"Shop","payload":"browse"}]'` — custom persistent menu (max 3 items)

The same profile is auto-configured when a Page connects via `POST /client/pages`, and editable per-page through `GET|PUT /client/pages/{page}/profile`.

> **Meta platform note:** the `greeting` field was removed from the Messenger Profile API (current Graph versions reject it with `(#100)` on write and return nothing on read). Ice breakers are the supported replacement for the first-touch welcome UX; Thunder Bot no longer sends or reads `greeting`.
