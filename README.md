# PromptEdit Images

A Laravel 13 + Vue 3 + Inertia app that sells image generations from the Pixelforge API at cost plus 25%.

## Run it locally

```bash
composer install && npm install && npm run build
cp .env.example .env && php artisan key:generate
php artisan migrate --seed          # test@example.com / password, admin, $1.00 credit (local only)
php artisan queue:work              # submits and polls generations
php artisan schedule:work           # reconcile job every 5 minutes
```

Set `PIXELFORGE_API_KEY` and `PIXELFORGE_WEBHOOK_SECRET` in `.env`. Pixelforge needs a public webhook
URL, so in development point it at a tunnel (for example `cloudflared tunnel --url http://localhost`)
plus `/webhooks/pixelforge`. Give a user the admin report with `php artisan app:make-admin you@example.com`.

Tests: `php artisan test`. They never reach the real API (`Http::preventStrayRequests()`).

## How a generation flows

1. **Quote.** The page fetches `GET /v1/pricing` (cached 10 min) and shows the estimate as you type.
   `resources/js/lib/money.ts` copies the server maths with BigInt, so the browser shows the same numbers.
2. **Reserve.** `GenerationService::create` locks the user row, checks the balance against the *maximum*
   possible price, then saves the generation (`pending`) and a `hold` ledger row for that maximum.
   The submit job is dispatched `afterCommit`.
3. **Submit.** `SubmitGeneration` calls `POST /v1/generations`. Our UUID `ref` is both the
   `Idempotency-Key` and `metadata.ref`. On 429/503/network errors the job is released with
   `max(Retry-After, 2^attempt)` capped at 60s, up to 8 tries. Each retry reuses the same key, so a lost
   response can't create a second generation. Policy, validation and auth errors mark it `rejected`
   and release the hold.
4. **Complete.** Webhooks and polling both feed one method, `GenerationService::applyRemote`.
5. **Settle.** On `succeeded` the exact cost is computed from `usage` × `rates` (the rates fixed at
   creation), and we write `release` (+max) and `charge` (−price). On `failed` we only release, so
   failed images are free.

## Money

- All amounts are integer **nanodollars** (1e-9 USD) in `bigint` columns. Pixelforge reports
  `cost_usd` to 9 decimals, so that is the smallest unit we need, and integers avoid float errors.
- `tokens × rate / 1,000,000` is calculated with `Brick\Math\BigDecimal`. User price is
  `ceil(cost × 125 / 100)`, so rounding always favours the business by under one nanodollar.
- Balance = `SUM(amount_nano)` of the user's `credit_transactions`. Nothing stores a balance that
  could drift.
- **Why reserve the maximum?** Prompt token variance (±15%) and reasoning tokens are only known at
  the end. Holding the worst case means a user can never spend more than they have, even with several
  generations running at once. The page shows estimate, range and reserved amount.

## Webhooks: duplicates, order, races

- **Signature:** HMAC-SHA256 of `"{t}.{raw body}"` with the signing secret, compared with
  `hash_equals`. Timestamps older than 5 minutes are rejected (replay protection). Any `v1` may match,
  which allows secret rotation. The route sits outside the `web` group, so it has no session or CSRF.
- **Duplicates:** `webhook_events.event_id` is unique. The event insert and the state change share one
  transaction, so a redelivery hits the unique index, rolls back and returns 204. As a second guard,
  the ledger has a unique index on `(generation_id, type)`, so even a resend with a new event id can't
  charge twice.
- **Out of order:** statuses have a rank (`pending 0 < queued 1 < processing 2 < final 3`). A
  generation only moves forward, so a late `processing` after `succeeded` is ignored.
- **Webhook before the create response:** we match on `metadata.ref`, not the Pixelforge id, so an
  early event still finds its row and fills in `pixelforge_id`.
- **Concurrency:** `applyRemote` takes `lockForUpdate` on the generation row, so a webhook and a poll
  arriving together settle once.
- **Lost webhooks:** `PollGeneration` checks every 30s for up to an hour, and
  `generations:reconcile` re-checks anything stuck, every 5 minutes.

## Operators report (`/admin/report`)

Per UTC day and per user: credits charged, provider cost and profit. A generation counts on the UTC day
it **completed**, the same rule Pixelforge's `GET /v1/usage` uses. So each day's provider cost and
count can be compared exactly with the API, and the report shows ✓ or ✗ per day.

## Balances

New users get $1.00 of welcome credit. "Buy $5.00 credits" adds a `purchase` ledger row (demo only,
no payment). Generation is blocked in the UI and on the server when the balance is below the maximum price.

## Trade-offs and next steps

- Image URLs expire after 24h. Next step: copy each image to our own storage (S3/R2) on success.
- The history uses Inertia partial reloads every 2.5s while something is running. With more users I'd
  switch to broadcasting (Reverb) triggered from `applyRemote`.
- SQLite is fine for the demo. In production I'd use Postgres, where `lockForUpdate` is a real row lock.
