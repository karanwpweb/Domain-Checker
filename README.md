# Domain Checker

Internal tool for qualifying backlink domains. Enter a domain, and it crawls the site for
restricted content, classifies the site's **niche**, pulls Ahrefs Domain Rating and Semrush
organic traffic, applies configurable rules, and returns **PASS / REVIEW / FAIL** with a
full audit trail.

Domain-level evaluation only, never per-page.

## How a check works

```
normalize URL -> crawl site -> keyword rules
                                    |
                    FOUND ----------+---------- NOT FOUND
                      |                              |
                   FAIL                     AI classifier (one call)
              (no API spend)                -> niche + second opinion
                                                     |
                                              fetch Ahrefs DR
                                              fetch US traffic
                                              fetch worldwide traffic *only if DR is low*
                                                     |
                                              rules engine -> PASS / REVIEW / FAIL
```

**Niche** (e.g. "Technology", "Home Cooking") is reported for information — no
pass/fail rule depends on it. It requires the AI classifier; without one the tool still
runs on the keyword layer and says why the niche is unavailable.

Two deliberate cost optimizations, both enforced in code and covered by tests:

1. **Restricted content is a hard fail that short-circuits.** No Ahrefs or Semrush call is
   made for a domain already rejected on content grounds.
2. **Worldwide traffic is only fetched when it can change the answer.** Semrush has no
   worldwide aggregate — summing its per-country rows costs ~1,000 API units per domain
   versus ~10 for US alone. Since worldwide traffic only matters inside the low-DR
   exception, it's skipped whenever DR already clears the minimum.

Missing or unreachable provider data always yields **REVIEW**, never a silent FAIL.

## Default rules

| Setting | Default |
|---|---|
| Minimum DR | 55 |
| Minimum US organic traffic | 1,000 |
| Low-DR exception | enabled |
| — minimum worldwide traffic | 20,000 |
| — minimum US share | 10% |
| — result | REVIEW |
| Restricted content found | FAIL (hard override) |
| Content policy unclear | REVIEW |
| Provider data unavailable | REVIEW |

All configurable; each result stores the exact thresholds it was judged against.

## Stack

- **Backend** — Laravel 12, PHP 8.4, Sanctum (API tokens), Spatie Permission (RBAC)
- **Frontend** — Next.js 16 (App Router), TypeScript, Tailwind
- **Database** — PostgreSQL (SQLite for local dev)
- **Queue** — Laravel database driver, no Redis and no Docker required

## Setup

Requires PHP 8.4+, Composer, Node 20.9+, and PostgreSQL (or just SQLite for local dev).

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
```

```bash
cd frontend
npm install
```

Add your provider credentials to `backend/.env`:

```
AHREFS_API_KEY=      # a free "public endpoints" API v3 key is sufficient
SEMRUSH_API_KEY=
OPENAI_API_KEY=      # optional; needed for niche classification
OPENAI_MODEL=gpt-4.1-mini
```

The OpenAI account needs billing credit — a key with no quota returns HTTP 429
`insufficient_quota`, and the tool will report the niche as unavailable while still
producing verdicts.

> **Windows note:** the official php.net Windows build ships without a CA certificate
> bundle, which makes every outbound HTTPS request fail with cURL error 60. Download
> <https://curl.se/ca/cacert.pem> and point both `curl.cainfo` and `openssl.cafile` at it
> in `php.ini`.

## Running

Three processes:

```bash
cd backend && php artisan serve      # API on :8000
cd backend && php artisan queue:work # required — checks run on the queue
cd frontend && npm run dev           # UI on :3000
```

On Windows, `start.bat` launches all three in their own windows.

Then open <http://localhost:3000>. The seeder creates `admin@example.com` / `password`.

Without the queue worker running, submitted checks stay at "queued" — the UI says so
rather than hanging silently.

## Tests

```bash
cd backend && php artisan test
```

The rules engine, domain normalizer, crawler, content analyzer, and provider adapters are
all covered without spending API credits (HTTP is faked). Every edge case in the spec's
decision table is a test fixture.

## Roles

| Role | Can do |
|---|---|
| Admin | everything, including settings and review |
| SEO Team Member | run checks, view results, review |
| Viewer | read-only |

## Docs

- `PLAN.md` — build plan, architecture, confirmed provider behavior and costs, open questions
- `task(20260819-055811).md` — the original specification (source of truth for the rules)
