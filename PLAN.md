# Backlink Domain Qualification Tool — Build Plan

Internal tool: SEO team enters a domain (or bulk-uploads a list), the system crawls it,
classifies restricted content, pulls Ahrefs DR + Semrush traffic, and returns
**PASS / REVIEW / FAIL** against configurable rules. Domain-level only, never per-page.

This plan supersedes the earlier Python/FastAPI draft. Source of truth is
`task(20260819-055811).md` — this document restates it as a build plan, in build order,
and records four deviations from it, found during review and live provider testing (see §0).

**Status (2026-08-20):** Backend is functionally end-to-end for single-domain checks,
verified against the real Ahrefs/Semrush APIs and real crawls (not just mocked tests).
PHP 8.4, Composer, and PostgreSQL 17 installed natively; `backend/` (Laravel 12 + Sanctum
+ Spatie Permission) and `frontend/` (Next.js 16 / TS / Tailwind) both built.
Running against sqlite (full Postgres switch is pending the superuser password reset —
§3a). Built, with **97 passing tests**: full migration set (§5) + Eloquent models, role/
category/settings seeders, `DomainNormalizer`, `QualificationEngine` (fix #1/#4 regression
guards included), `AhrefsDomainRatingProvider` + `SemrushTrafficProvider` (confirmed
against live APIs), `DomainCrawler` (homepage + policy pages + sitemap, blocked/timeout/
error detection), the full content cascade — `RestrictedContentAnalyzer` (keyword +
context layers) and `OpenAiContentClassifier` (AI layer + niche) merged by
`ContentAnalysisPipeline` — `DomainCheckOrchestrator` (enqueue/process split
so a slow crawl never blocks an HTTP request), a database-queue job, and the API: auth
(Sanctum tokens), `POST/GET /domain-checks`, review queue + approve/reject, role-gated
(Admin/SEO Team Member can submit+review, Viewer is read-only). Also fixed: this PHP
Windows build ships with no CA bundle, silently breaking all outbound HTTPS until
configured (§3a) — found via a live smoke test, not by inspection.

**Frontend is live and verified in a browser.** Next.js 16 (App Router, Tailwind) at
`http://localhost:3000`, talking to the API at `http://localhost:8000/api` via Sanctum
bearer tokens (CORS allow-list driven by `FRONTEND_ORIGINS`). Screens built: login, single
domain checker (submits, then polls until the queued job finishes, then renders the §12
result layout — ✓/✕ decision explanation, restricted-content section, metrics section),
history with verdict filter, and the review queue with approve/reject + notes. Viewer role
is read-only in the UI, mirroring the API's route middleware. All three screens were
driven end-to-end in a real browser against real Ahrefs/Semrush data (wikipedia.org → DR
97 → PASS; a seeded low-DR exception → REVIEW → approved, with the automated verdict
confirmed preserved per §13).

Also fixed during that verification: the crawler was fetching its ~14 policy-page slugs
sequentially, making one check take **28 seconds**. Now pooled concurrently via
`Http::pool` — same evidence, **5 seconds**. Mattered enough to fix before bulk runs
multiply it.

**Niche is shown in the UI** (fix #3): as a badge on the result screen and a column in
history. When the classifier can't run, the UI states *why* in plain language rather than
rendering a blank — e.g. "OpenAI account has no billing credit". Verified in-browser.

⚠️ **The OpenAI key currently has no billing quota**, so niche is unavailable in practice
right now. Confirmed live: the key authenticates and lists models fine, but every
completion returns HTTP 429 `insufficient_quota` on all models tried. Adding credit at
<https://platform.openai.com/account/billing> is the only step needed — no code change.
Until then the tool runs on the keyword layer alone and still produces real verdicts (§3a).

Not yet started: bulk upload (CSV/XLSX/paste) + queue-monitor UI, Settings CRUD endpoints
and screen, and export to CSV/XLSX. Semrush's per-domain cost for low-DR exceptions (§3)
plus per-domain OpenAI cost (§3a) are the operational risks to watch once real volume
starts.

### Running it locally

Three processes, no Docker:

```bash
cd backend && php artisan serve                 # API on :8000
cd backend && php artisan queue:work            # required — checks run on the queue
cd frontend && npm run dev                      # UI on :3000
```

Seeded dev login: `admin@example.com` / `password` (from `DatabaseSeeder`). Without the
queue worker running, submitted checks sit at "queued" forever — the UI says so explicitly
rather than hanging silently.

**Confirmed constraint: Laravel backend, no Docker.** Everything runs natively on the
Windows dev machine — no containers, no `docker-compose`. This machine currently has
Node.js and Git but not PHP, Composer, PostgreSQL, MySQL, or Redis (checked directly via
`php -v` / `composer -V` / `psql --version` / `redis-cli --version`, all "not found"), so
§3a below covers the native install path, and Redis is dropped from the MVP stack
specifically because it has no official native Windows build and would otherwise be the
one dependency pulling us back toward wanting Docker (see §4).

---

## 0. Fixes applied from spec review

1. **Early return on restricted-content FOUND.** The spec's §9 pseudocode calls
   `fetch_DR()` / `fetch_worldwide_traffic()` / `fetch_US_traffic()` unconditionally after
   the content check, but §8 (Decision Priority) and §14 (workflow) both require skipping
   metrics entirely when content is FOUND — coded literally, §9 would burn Ahrefs/Semrush
   credits on domains that are going to FAIL regardless. `rules.py` below makes the return
   explicit: **content check runs first and short-circuits before any paid API call.**
2. **Diagram gaps.** The spec's high-level diagram doesn't show the cache short-circuit
   (§3/§16: a cache hit should skip crawler *and* metrics) or the auth/roles layer (§22).
   Both are added to §4 below.
3. **Niche / website category added (2026-08-20).** A genuine gap, not an oversight in
   reading the spec: `task(20260819-055811).md` only ever models **restricted** categories
   (casino, gambling, …) — it never asks what the site is actually *about*. The team needs
   the site's own subject matter ("Technology", "Home Cooking") visible when qualifying a
   domain, so **niche is now a first-class output**, stored per check and shown in the UI.
   It is deliberately *not* a qualification gate — no PASS/FAIL rule reads it — so the
   §2 rule engine is untouched. See §3a for how it's produced and §5 for storage.

4. **Worldwide-traffic fetch made conditional (added 2026-08-19, post live-testing).**
   Not a spec issue — a real-account cost discovery. Semrush has no worldwide-traffic
   endpoint; approximating it by summing every country's `domain_ranks` row costs
   ~1,000+ API units per domain (confirmed live) versus ~10 units for US traffic alone.
   Since §2's rule order only ever reads worldwide traffic inside the low-DR exception,
   `QualificationEngine` now treats a null worldwide value as "not needed" whenever DR
   already clears `dr_min`, and as genuinely missing data only when it was required.
   Full details and the confirmed endpoints are in §3.

---

## 1. Scope & assumptions

- **Input:** single domain URL, or bulk (CSV/XLSX/paste). Domain-level evaluation only.
- **Multi-user**, role-based: Admin, SEO Team Member, Viewer (spec §22).
- Verdicts: **PASS / REVIEW / FAIL** (plus **ERROR** for invalid input, per spec §9).
- Restricted content is a **hard override** — no DR or traffic value can PASS a domain
  where restricted content is FOUND.
- Missing/unreliable third-party data → **REVIEW**, never a silent FAIL.

---

## 2. Rule engine — exact semantics (spec §§2, 7–9)

Evaluation order (must be enforced in this order, not just documented):

```
1. Validate input syntax                          -> invalid: ERROR
2. Normalize domain (§5)
3. Check cache (content classification + metrics have independent TTLs, §16)
   -> full cache hit: return stored verdict, no crawl, no API calls
4. Crawl + classify restricted content
5. IF restricted_content == FOUND
       -> FAIL, reason "restricted_content:<category>"
       -> STOP. Do not fetch DR or traffic. (fix #1, §0)
6. Fetch DR (Ahrefs), worldwide traffic (Semrush), US traffic (Semrush)
   -> any required fetch fails after retries -> REVIEW, reason "<metric>_unavailable"
   -> partial data (one metric present, other missing) -> REVIEW, never guess
7. Compute us_share = us_traffic / worldwide_traffic
8. IF restricted_content == UNCLEAR
       -> REVIEW, reason "content_policy_unclear" (metrics still stored for the reviewer)
9. IF DR >= dr_min AND us_traffic >= us_traffic_min
       -> PASS
10. ELSE IF low_dr_exception_enabled
        AND DR < dr_min
        AND worldwide_traffic >= exception_worldwide_min
        AND us_share >= exception_us_share_min
       -> configured_exception_result (default REVIEW; admin may set PASS)
11. ELSE
       -> FAIL, reason "dr_and_traffic_below_threshold"
```

### Defaults (spec §30 — all editable in Settings)

| Setting | Default |
|---|---|
| `dr_min` | 55 |
| `us_traffic_min` | 1,000 |
| `low_dr_exception_enabled` | true |
| `exception_worldwide_min` | 20,000 |
| `exception_us_share_min` | 10% |
| `exception_result` | REVIEW |
| restricted content FOUND | FAIL |
| restricted content UNCLEAR | REVIEW |
| required metric unavailable | REVIEW |
| cache duration | 30 days |

### Worked edge cases (spec §10 — becomes the test suite, one fixture per row)

| DR | Worldwide | US | US share | Content | Verdict | Why |
|---|---|---|---|---|---|---|
| 85 | 500,000 | 150,000 | 30% | Casino | **FAIL** | content override beats everything |
| 70 | 100,000 | 500 | 0.5% | none | **FAIL** | US traffic < min; DR not low so no exception |
| 43 | 80,000 | 12,000 | 15% | none | **REVIEW** | exception: DR<55, worldwide≥20k, share≥10% |
| 43 | 80,000 | 4,000 | 5% | none | **FAIL** | exception fails on share (<10%) |
| 67 | 31,000 | 8,400 | 27.1% | none | **PASS** | clears DR + US-traffic minimums |
| any | — | — | — | unclear | **REVIEW** | metrics still recorded if available |
| any | — | — | — | n/a | **REVIEW** | Ahrefs/Semrush fetch failed after retries |
| 60 (exactly) | | 1,000 (exactly) | | none | **PASS** | inclusive `>=`, document it |
| 60 | 2,000 | 800 | 40% | none | **FAIL** | high share doesn't help — exception requires DR **< 55**, and share alone isn't a PASS path outside the exception |

That last row matters: unlike the discarded draft, **US share never substitutes for the
absolute US-traffic minimum on the PASS path** — share only matters inside the low-DR
exception. Don't reintroduce an OR-based share/absolute PASS gate; it's not this spec.

---

## 3. Data dependency

- **Ahrefs** — Domain Rating (DR), 0–100, native metric. Spec's DR source of record.
- **Semrush** — worldwide organic traffic, US organic traffic (domain-level, not per-page).
- **AI provider** (configurable) — restricted-content classification, confidence, evidence.
- Both Ahrefs and Semrush calls sit behind a service interface so providers are swappable
  later (spec §19): `DomainRatingProvider`, `TrafficProvider`.
- Build a `MockProvider`/fake for both before wiring real credentials — it's the only way
  to get deterministic tests for the rule engine in §2 without spending API credits.

### Confirmed against live accounts (2026-08-19)

**Ahrefs.** The project's key is scoped to "API v3 for public endpoints" (a free-tier
key, 0 cost) — it works for exactly what the spec needs and nothing more:

```
GET https://api.ahrefs.com/v3/public/domain-rating-free?target={domain}
Authorization: Bearer {AHREFS_API_KEY}
-> { "domain_rating": { "domain_rating": 94.0, "license": "..." } }
```

No paid Site Explorer subscription required. Implemented as `AhrefsDomainRatingProvider`.

**Semrush.** The classic Analytics API (`type=domain_ranks`) has **no worldwide
aggregate** — it returns exactly one country's traffic per call. Omitting `database`
returns one CSV row *per country with any data* (~130 rows for a real domain), and each
row costs ~10 API units — confirmed live: one such call consumed 1,230 of the account's
50,000-unit balance in a single domain lookup. A dedicated Traffic Analytics summary
endpoint (`/analytics/ta/api/v3/summary`) would give a true worldwide number in one cheap
call, but returned `API DISABLED` — this account doesn't have that add-on.

Decision (given the user's priority is US traffic): **worldwide traffic is only fetched
when the qualification engine actually needs it.** Looking at the rule order in §2, that's
exactly the low-DR exception branch — when DR already clears `dr_min`, the verdict is
fully decided by DR + US traffic alone, and worldwide is never consulted. So:

```
GET https://api.semrush.com/?type=domain_ranks&key={key}&domain={domain}
    &database=us&export_columns=Db,Ot          <- always, ~10 units
GET https://api.semrush.com/?type=domain_ranks&key={key}&domain={domain}
    &export_columns=Db,Ot                      <- only if DR < dr_min, ~1,000+ units,
                                                   sum the Ot column across all rows
```

`ERROR 50 :: NOTHING FOUND` means "no organic traffic in this market" and is treated as
`traffic = 0` (a real, cheap answer), not a fetch failure — any other `ERROR ...` body is
a genuine failure -> REVIEW. Implemented as `SemrushTrafficProvider`, with
`QualificationEngine` updated (§0 fix #4) so a deliberately-skipped worldwide fetch is
never confused with missing data.

⚠️ This still means a domain check where DR *is* low costs ~1,000+ Semrush units. At the
current 50,000-unit balance that's only ~40–50 such domains before the balance runs out —
budget bulk-batch sizes accordingly, or revisit the Traffic Analytics add-on (§11).

### Restricted-content detection cascade (spec §§4, 18)

1. **Rules layer** — exact terms, keyword groups, phrase matching, URL/category patterns,
   nav/category names. Free, instant, catches the obvious majority.
2. **Context layer** — suppress false positives (a news article *about* gambling
   regulation, a tech site discussing crypto technically, editorial policy mentioning
   adult content only to prohibit it).
3. **AI classification layer** — only when 1–2 don't resolve confidently. Fed homepage
   text, category labels, recent post titles/excerpts, guest-post/sponsored-content policy
   pages, and the rule-layer hits. Returns `{category, status, confidence, reason,
   evidence[]}`.

Outcomes: **FOUND** (FAIL, hard override) / **NOT FOUND** (continue to metrics) /
**UNCLEAR** (REVIEW, metrics still collected when possible).

Cache classification results independently from DR/traffic — content policy changes far
less often than traffic, so give it its own TTL (spec §16 "independent cache timestamps").

### Niche classification + the AI layer — as implemented

**Provider: OpenAI** (resolves §11 open question #2), model `gpt-4.1-mini`, both
configurable via `OPENAI_API_KEY` / `OPENAI_MODEL`. Behind the `ContentClassifier`
interface, so swapping provider touches one class.

Niche and the AI restricted-content opinion come from **one** request — the evidence is
identical and a second call would double cost for nothing. The request uses Chat
Completions with a strict `json_schema` response format, so the model cannot return prose
or drift from the shape; no response-parsing heuristics are needed.

`ContentAnalysisPipeline` sequences the layers, and the ordering is a cost decision
consistent with the rest of the tool:

| Rules layer says | AI call? | Result |
|---|---|---|
| crawl failed / no evidence | no | UNCLEAR → REVIEW (nothing to classify) |
| FOUND (keyword hit) | **no** | FAIL. Domain is already rejected; the matched restricted category is the useful label anyway |
| NOT_FOUND | yes | one call returns the niche **and** a second opinion on restricted content |

AI verdict handling:

- `found` **and** confidence ≥ threshold (default 0.7, spec §11) → FOUND → FAIL
- `found` but **below** threshold → downgraded to **UNCLEAR** → REVIEW. A hesitant model
  must send the domain to a human, never permanently reject it.
- `unclear` → UNCLEAR → REVIEW
- `not_found` → NOT_FOUND, continue to metrics

**Degradation is explicit.** If the call fails for any reason — no key, no billing quota,
timeout, unparsable body — the keyword verdict stands, `niche` stays null, and the reason
is recorded in `classifier_error` and surfaced in the UI. The alternative (forcing REVIEW
on every AI outage) would send *every* domain to manual review the moment quota lapses,
making the tool unusable exactly when it's least convenient. Spec §20 allows this
explicitly: "use rule-based results if confidence is sufficient". The trade-off is that a
rules-only pass is weaker evidence than rules+AI, which is why `analysis_source`
(`rules` vs `rules+ai`) is stored on every check and shown in the result view — a reviewer
can always see whether the AI layer actually ran.

**Cost.** One classification call per clean domain, capped at 12 evidence pages × 1,500
chars to bound tokens. Restricted-content hard-fails cost nothing. Worth watching at bulk
volume alongside the Semrush figure above.

---

## 3a. Local development environment (no Docker)

Native installs only, no containers:

| Component | Install (Windows, no Docker) |
|---|---|
| PHP 8.3+ | Official Windows build, or `scoop install php` / `choco install php` |
| Composer | Official Windows installer (`Composer-Setup.exe`) |
| Laravel | `composer create-project laravel/laravel backend` once PHP + Composer exist |
| PostgreSQL | Official native Windows installer (EDB) — runs as a Windows service |
| Node.js 24 / npm | Already installed |
| Frontend | `npx create-next-app` — no new native dependency |
| Queue worker | `php artisan queue:work` using the **database** driver (see §4) — no Redis |
| Local runtime | `php artisan serve` for the API, `npm run dev` for the frontend, both plain processes — nothing to containerize |

If the queue worker needs to survive terminal closes / reboots without Docker, run it as
a Windows service via NSSM, or trigger it from Task Scheduler — no container runtime
needed either way.

⚠️ **The official php.net Windows build ships with no CA certificate bundle.** Every
outbound HTTPS call (Ahrefs, Semrush, and the crawler hitting any HTTPS site) fails with
cURL error 60 "unable to get local issuer certificate" until this is fixed — confirmed
live, and the crawler silently falling back to plain `http://` for a site that's actually
`https://` is a symptom of the same root cause. Fix once per machine:

```powershell
$phpPath = "<your PHP install dir>"
curl.exe -o "$phpPath\cacert.pem" https://curl.se/ca/cacert.pem
# then in php.ini:
#   curl.cainfo = "<phpPath>\cacert.pem"
#   openssl.cafile = "<phpPath>\cacert.pem"
```

Any fresh native Windows PHP install needs this — worth scripting into a setup step
rather than rediscovering it later.

---

## 4. Architecture

```
                         SEO TEAM / ADMIN
                                |
                                v
                      +-------------------+
                      |   WEB DASHBOARD   |
                      |   Next.js/React   |
                      +---------+---------+
                                |
                                v
                      +-------------------+
                      |   AUTH / RBAC     |   Admin / SEO Team / Viewer
                      +---------+---------+   (added — spec §22, missing from
                                |              the spec's own §25 diagram)
                                v
                      +-------------------+
                      |    BACKEND API    |
                      |      Laravel      |
                      +---------+---------+
                                |
                +---------------+----------------+
                |                                |
                v                                v
      +-------------------+             +-------------------+
      | DOMAIN NORMALIZER |             | SETTINGS / RULES  |
      +---------+---------+             +---------+---------+
                |                                 |
                v                                 |
      +-------------------+                       |
      |  CACHE / HISTORY  |---- full cache hit ----+--> RESULT DASHBOARD
      +---------+---------+   (skip crawl + all      (added — spec §3/§16 cache
                |             metric calls entirely)  short-circuit, missing from
                | cache miss / stale                  the spec's own §25 diagram)
                v
      +-------------------+
      | QUEUE (DB driver) |   (added — Laravel `jobs` table, no Redis/Docker;
      | dispatch + retry  |    same Postgres instance, see §3a/§4 stack note)
      +---------+---------+
                |
                v
      +-------------------+
      |  DOMAIN CRAWLER   |
      +---------+---------+
                |
                v
      +--------------------------+
      | RESTRICTED CONTENT ENGINE|<---- Settings / Rules
      | Rules + Context + AI     |
      +------------+-------------+
                   |
         +---------+---------+
         |                   |
         v                   v
    FOUND -> FAIL      NOT FOUND / UNCLEAR
    (STOP — no DR/            |
     traffic fetch,           v
     fix #1 §0)      +-------------------+
                      | METRIC ORCHESTRATOR|   (bulk runs also dispatch
                      +---------+---------+    through the same DB queue)
                                |
                     +----------+----------+
                     |                     |
                     v                     v
             +---------------+     +---------------+
             | AHREFS DR     |     | SEMRUSH       |
             | PROVIDER      |     | TRAFFIC       |
             +-------+-------+     +-------+-------+
                     |             Worldwide + US
                     +----------+-----------+
                                |
                                v
                      +-------------------+
                      |   RULES ENGINE    |   (§2 order, UNCLEAR checked
                      +---------+---------+    before PASS criteria)
                                |
                   +------------+------------+
                   |            |            |
                   v            v            v
                 PASS         REVIEW        FAIL
                   |            |            |
                   +------------+------------+
                                |
                                v
                      +-------------------+
                      |  DATABASE / AUDIT |
                      +---------+---------+
                                |
                      +---------+----------+
                      |                    |
                      v                    v
                RESULT DASHBOARD      REVIEW QUEUE
                                           |
                                     APPROVE / REJECT
```

### Service layout (spec §26)

```
Frontend (Next.js)
   |
Backend Controller (Laravel)
   |
DomainCheckService
   |
   +-- DomainNormalizer
   +-- CacheService                (independent TTLs: content vs metrics)
   +-- CrawlService
   +-- RestrictedContentService
   |      +-- KeywordDetector
   |      +-- CategoryDetector
   |      +-- PolicyDetector       (guest-post / sponsored-content pages)
   |      +-- AIClassifier
   |
   +-- DomainRatingProvider (Ahrefs)
   +-- TrafficProvider (Semrush)
   +-- QualificationEngine         (§2 rule order, pure function — no I/O)
   +-- ResultExplanationService
   +-- AuditService
   +-- ManualReviewService
```

**Stack:** Next.js/React frontend, Laravel REST API, PostgreSQL (or MySQL), Laravel Queue
using the **database driver** for crawling/bulk/API calls/retries. This deviates from the
spec's Redis suggestion (§23) deliberately: no Docker means no easy Redis on Windows, and
the database driver needs nothing beyond the Postgres instance we're already installing —
zero extra services, same durability guarantees for job retries. Revisit Redis later only
if queue throughput actually becomes a bottleneck (see §11).

---

## 5. Data model (spec §24)

```
users                    id, name, email, password_hash, role, created_at
domains                  id, normalized_domain, created_at
domain_checks            id, domain_id, user_id, status, submitted_at
crawl_runs               id, domain_check_id, status, pages_crawled, started_at, finished_at
crawl_evidence           id, crawl_run_id, url, page_type, excerpt, fetched_at
domain_content_analysis  id, domain_check_id, category, status(found|not_found|unclear),
                         confidence, reason, evidence_refs (JSON),
                         niche, niche_confidence, niche_reason,      -- fix #3
                         analysis_source(rules|rules+ai), classifier_error
                         -- `category` names a RESTRICTED category when one is detected;
                         -- `niche` is the site's own subject matter. Different things.
domain_metrics           id, domain_check_id, dr, dr_source, dr_fetched_at,
                         worldwide_traffic, us_traffic, us_share,
                         provider_status (JSON), errors (JSON)
qualification_results    id, domain_check_id, ruleset_version, automated_status,
                         reason, exception_triggered (bool), thresholds_used (JSON)
manual_reviews           id, domain_check_id, reviewer_id, decision, notes, reviewed_at
restricted_categories    id, slug, label, enabled, updated_at
restricted_keywords      id, category_id, term, type(keyword|phrase|url_pattern|exclusion)
settings                 id, key, value, updated_at, updated_by     -- versioned
api_logs                 id, provider, domain_check_id, request, response, status, cost, at
bulk_jobs                id, user_id, filename, status, counts (JSON), created_at
bulk_job_domains         id, bulk_job_id, domain_check_id
audit_log                id, actor_id, action, before (JSON), after (JSON), at
```

`qualification_results.ruleset_version` pins the thresholds a batch/check used, so editing
`dr_min` later doesn't retroactively change past verdicts and lets you re-score stored
metrics without re-spending API credits.

---

## 6. Screens (spec §§12, 22, 23)

1. **Login** — role-based access (Admin / SEO Team Member / Viewer).
2. **Single Domain Checker** — enter URL, see live status (queued → crawling →
   classifying → fetching metrics → done), then the result screen.
3. **Result screen** (spec §12) — header (domain, verdict, timestamp), **niche badge with
   confidence** (fix #3; when unavailable it says why, e.g. missing OpenAI billing, rather
   than showing a blank), restricted-content section per category (status/confidence/
   evidence/example URLs/`analysis_source`), metrics section (DR, required DR, worldwide/US
   traffic, US%, exception thresholds), plain-language decision explanation (✓/✕ per rule,
   spec's worked examples).
4. **Bulk Checker** — CSV/XLSX/paste upload, background queue, progress screen
   (Queued/Processing/Completed/Review Required/Failed), export CSV/XLSX.
5. **Review Queue** — REVIEW items awaiting a human decision; approve/reject + notes;
   stores `automated_status` and `human_decision` separately — human review never
   overwrites the automated result (spec §13).
6. **History** — past checks with a **Niche column**, filter by verdict/domain/date.
7. **Settings** — DR threshold, US traffic min, exception thresholds + toggle + result,
   restricted-category CRUD (keywords/phrases/aliases/exclusions), API keys (encrypted at
   rest, never sent to frontend JS), timeouts, retry counts, rate limits, cache duration,
   crawl depth/page caps.
8. **API/usage logs** — provider call history, cost tracking, failures.

---

## 7. Domain input & normalization (spec §3)

```
strip http:// https://
strip www.
strip path, query string, fragment
lowercase
resolve registrable/root domain (Public Suffix List — handles .co.uk, .com.au correctly)
validate syntax; reject invalid/non-public input -> ERROR
check cache before doing anything else
```

Bulk adds: CSV/XLSX/TXT/paste, auto-detect the domain column, dedupe within batch, flag
cross-batch duplicates already checked, cap rows with a clear message (not silent
truncation), and show a pre-flight validation report (valid / rejected / cache hits / to
fetch / estimated cost) before anything bills.

---

## 8. Crawler requirements (spec §17)

- Same-domain links only; respect configured rate limit, timeout, max depth/pages.
- Parse sitemap when available; sample homepage, nav, footer, category/archive pages,
  About, Write-for-Us/Guest-Post/Contributor/Sponsored-Content/Advertise pages, editorial
  policy, recent article titles/excerpts, internal search where available.
- Record every crawled URL used as evidence.
- Handle redirects and canonical domains.
- Detect blocked/challenged sites (Cloudflare challenge, bot block, 403, timeout, 5xx,
  JS-only content, no usable HTML) → **REVIEW**, reason "content_policy_unclear" — never
  guess from a failed crawl.

---

## 9. Failure handling (spec §§8, 20)

| Failure | Result |
|---|---|
| Ahrefs unavailable after retries | REVIEW — "DR unavailable" |
| Semrush unavailable after retries | REVIEW — "traffic data unavailable" |
| Partial traffic (worldwide yes, US no, or vice versa) | REVIEW — never guess the missing side |
| Classifier unavailable | fall back to rule-layer result if confidence is sufficient, else REVIEW |
| Crawl blocked/challenged | REVIEW |
| Invalid domain input | ERROR |
| Restricted content FOUND | FAIL, hard override, stop before any paid API call |

Never automatically FAIL a domain because a third-party API is temporarily unavailable.

---

## 10. Build phases (spec §27, restated as delivery order)

| Phase | Deliverable |
|---|---|
| **1 — Foundation** | Auth, roles/permissions, DB schema, settings framework, restricted-category CRUD, domain normalizer |
| **2 — Content qualification** | Crawler, sitemap parsing, keyword/context/AI classification cascade, FOUND/NOT FOUND/UNCLEAR with evidence + confidence |
| **3 — Metrics** | Ahrefs DR adapter, Semrush traffic adapter, retries/error handling, API logs, independent-TTL caching |
| **4 — Qualification engine** | `QualificationEngine` (plain PHP class, no I/O) as a pure function per §2 (content-check early return baked in from day one — fix #1), PASS/REVIEW/FAIL/exception logic, decision explanations, full Pest/PHPUnit suite from §2's edge-case table |
| **5 — Product UI** | Single-domain checker, result screen, evidence view, history, review queue, settings UI |
| **6 — Bulk operations** | CSV/XLSX/paste upload, queue processing, progress screen, batch export |
| **7 — QA & production readiness** | Unit + rules-engine tests, API integration tests, crawl-failure tests, false-positive tests, bulk-load tests, permission tests, security review, deployment, monitoring |

Recommend building `QualificationEngine` (Phase 4) against a mock DR/traffic provider and
canned crawler evidence *before* wiring real Ahrefs/Semrush credentials or a live crawler —
it's the part of the system that must be provably correct, and it's fully testable at zero
API/crawl cost.

---

## 11. Open questions

Resolved: backend is Laravel, native install, no Docker, no Redis (§0/§3a/§4).

Resolved: Ahrefs (free public-endpoint key) and Semrush (classic Analytics API) are both
live and working. Worldwide traffic is expensive (~1,000+ units/domain) and only fetched
when DR is below the minimum, per the user's priority on US traffic (§0 fix #4, §3).

1. **Semrush unit budget** — the account has 50,000 units and a low-DR domain check costs
   ~1,000+ units, so only ~40–50 such domains can be checked before the balance runs out.
   Worth deciding before real bulk runs: top up units, add the Traffic Analytics add-on
   (would make worldwide traffic cheap and accurate — currently `API DISABLED` on this
   account), or accept the current cap and monitor balance via `api_logs.cost`.
2. **OpenAI billing — blocking niche detection.** Provider is settled (OpenAI,
   `gpt-4.1-mini`) and the integration is built and tested, but the supplied key has **no
   quota**: it authenticates and lists models, yet every completion returns HTTP 429
   `insufficient_quota` (verified on `gpt-4.1-mini`, `gpt-4o-mini`, `gpt-4.1-nano`, so it's
   account-level, not model-level). Add credit at
   <https://platform.openai.com/account/billing> and niche starts populating with no code
   change. Also decide a monthly spend cap before bulk runs.
3. **Volume** — expected bulk batch sizes (tens/hundreds/thousands), combined with #1 and
   #2 above, determines whether the Semrush balance and OpenAI budget survive a real batch
   run.
4. **Exception result default** — spec says REVIEW by default with an admin option to set
   PASS later; confirm nobody wants PASS as the initial production default.
5. **Subdomains** — roll `blog.example.com` up to `example.com`, or evaluate independently?
   Not addressed in the spec; the normalizer currently defaults to rolling up (see
   `DomainNormalizer` docblock) — flag if that's wrong.
6. **Queue scaling** — the database queue driver is fine for MVP throughput; if bulk runs
   later need real concurrency/rate-limiting, revisit a native Windows-compatible Redis
   (e.g. Memurai) rather than reaching for Docker.
