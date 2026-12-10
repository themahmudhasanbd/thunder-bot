# Thunder Bot

**AI sales assistant for Facebook Messenger — free & open source (MIT).**

Thunder Bot answers your Facebook Page instantly — in Bangla or English — shows your catalog, and takes cash-on-delivery orders while you sleep. No hosted service, no sign-up, no subscription: clone it, run it on your own server, and it's yours.

⭐ If this helps your shop, star the repo — it helps other sellers find it.

## What it does

- **Instant Messenger replies** — AI answers customer questions on your Facebook Page, in Bangla or English
- **Product catalog** — customers browse what you sell, right inside the chat
- **Cash-on-delivery orders** — orders are taken in Messenger, no website needed
- **Human handoff** — when a chat needs you, it hands over instead of guessing
- **Dashboard** — a web dashboard to manage the bot, catalog, and orders

## Repository layout

One repository, both parts:

- `/` — the bot itself: Laravel API (Messenger webhooks, AI replies, catalog, COD orders, human handoff)
- `/dashboard` — the web dashboard & landing page (Next.js)

## Self-hosting

You need a server with PHP + Composer, Node.js, and a database (PostgreSQL in production).

**1. Backend (Laravel)**

```bash
git clone https://github.com/themahmudhasanbd/thunder-bot.git
cd thunder-bot
composer install
# create .env — set your database, Facebook Page token + webhook verify token, and AI provider keys
php artisan key:generate
php artisan migrate
php artisan serve
```

Point your Facebook Page's Messenger webhook at `https://your-domain/webhooks/messenger`, using the verify token from your `.env`.

**2. Dashboard (Next.js)**

```bash
cd dashboard
npm install
npm run build
npm start
```

Set the dashboard's environment so it talks to your backend API, then put both behind your reverse proxy (nginx) with HTTPS.

## License

MIT — free to use, modify, and self-host, including commercially.

Built by [Thunder Nexus](https://thundernexus.com).
