# Customer Search Performance: Diagnosis & Fix

**Date:** 2026-07-02
**Reported by:** Kangaroo Corp ("search function is getting very slow now we have more customers")

## Overview: What Was Done

### 1. Environment & hosting setup
- Fresh Laravel 12 skeleton app scanned, dependencies installed (Composer + npm), `.env` configured, app key generated, Vite assets built
- Linked to **Herd** as `kangaroo-corp-toy-project.test`

### 2. Database: moved from SQLite to MySQL
- Herd's built-in DB services need Herd Pro (not licensed here), so MySQL 8.4.9 was installed via `winget`
- Data directory initialized, root password set, `kangaroo_corp` database created
- Registered as the **`MySQL84` Windows service** (elevated via UAC) so it persists across reboots — not a temporary background process
- `.env` repointed to MySQL, migrations re-run, and the client's 1,116,001-row `mock-db-fake-data.sql` dump imported into `customers`

### 3. Diagnosed the slow search
Located the search in `CustomerController::index()`. Ruled out the "usual suspects" quickly: results were already paginated (`paginate(10)`) and there was no N+1 (no eager-loaded relations). The actual cause:

- `SHOW INDEX FROM customers` → only the `PRIMARY` key on `id`. Nothing on `name`/`email`/`phone`/`company`.
- The query used four `orWhere('col', 'LIKE', "%term%")` clauses — a **leading wildcard**, which can never use a B-tree index.
- `EXPLAIN` confirmed it: `type: ALL`, `key: NULL`, `rows: 1,104,699`, plus `Using filesort` (sorting by unindexed `created_at`).
- Measured baseline: **~0.96s** at the DB layer, **~2.0s** end-to-end per search request.
- Also checked `innodb_buffer_pool_size` (128MB, ~ same size as the table) — a real but secondary factor, not the root cause.

### 4. Applied the fix
- **Migration**: added a composite `FULLTEXT` index on `(name, email, phone, company)`. This required MySQL to rebuild the table (adds a hidden `FTS_DOC_ID` column) — took ~4m31s, one-time cost, no data loss.
- **Controller rewrite**: replaced the `LIKE` chain with `MATCH(...) AGAINST (? IN BOOLEAN MODE)`, converting each search word to a sanitized prefix term (`+term*`), and changed sort from `latest()` (`created_at`) to `orderByDesc('id')` to drop the filesort on the common path.

### 5. Verified the fix
- `EXPLAIN` now shows `type: fulltext` using the new index instead of a full scan.
- Realistic search (e.g. a specific email fragment): **1.44s → 0.0019s** at the DB level (~740x), **~2.0s → 0.069s** end-to-end.
- Worst-case stress test (searching a very common surname, 8,852 matches): **~2.0s → 0.45s** — still solid given that many rows genuinely match.
- Confirmed correct rendering through the live app via HTTP requests.
- Flagged and documented one deferred item: `innodb_buffer_pool_size` still at the 128MB default — recorded as a standing recommendation, not applied.

## Behavior trade-off

FULLTEXT does whole-word/prefix matching, not arbitrary substring matching. Searching `"oe"` will no longer match a name containing `"Doe"` mid-word (the old `LIKE` could); searching `"Do"` still will as a prefix match. This is the necessary trade-off for making search indexable at this scale.

---

## Recommendations for Further Optimization

Ranked roughly by impact vs. effort:

1. **Raise `innodb_buffer_pool_size`** (128MB → 512MB–1GB in `my.ini`, restart `MySQL84` service). Cheap, safe, and matters more as the table keeps growing past what fits in the current buffer pool.
2. **Enable the slow query log** (`slow_query_log=ON`, tune `long_query_time` down from 10s to ~0.5-1s). Currently off — without it, the next performance regression won't surface until staff complain again. Low effort, high diagnostic value.
3. **Add a regression test for search** — there's currently no automated test covering `CustomerController::index()` or search behavior at all. A simple feature test asserting a search returns expected results would catch any future change that accidentally reintroduces a full scan or breaks the `MATCH...AGAINST` query.
4. **Cache common/repeated searches** (`Cache::remember` keyed by search term + page, short TTL e.g. 60s). Now that the underlying query is fast this is lower priority, but worth it if you observe a lot of duplicate searches (e.g. multiple staff searching the same customer name repeatedly).
5. **Normalize phone number storage** if phone search is a meaningful use case — right now `phone` has wildly inconsistent formatting (`+1-206-512-2684`, `847.694.6421`, `(270) 735-3055`, etc.), and FULLTEXT tokenizes on punctuation, so a search across a formatting boundary (e.g. searching `2065` when stored as `+1-206-512-2684`) may not hit. A normalized digits-only column with a plain index would make phone search exact and fast.
6. **Reconsider FULLTEXT's word-boundary limitation** if the client actually needs true substring search (e.g., searching `"oe"` to find `"Doe"` mid-word). If that UX matters to them, the next step up is **Laravel Scout + Meilisearch**, which supports proper substring/fuzzy/typo-tolerant search — bigger lift (new service, indexing pipeline) but solves this cleanly if FULLTEXT's prefix-only matching turns out to be a problem in practice.
7. **Combine search with other filters carefully as the app grows** — if a future feature adds e.g. `WHERE status = 'active'` alongside the search, that column will need its own index (or be folded into a composite) to avoid reintroducing a scan on the filtered set.
8. **Operational hardening**: the MySQL service now persists across reboots, but there's no backup strategy for the data directory and no monitoring/alerting if the service stops. Worth a plan if this app is genuinely going into ongoing production use rather than staying a toy/demo project.

Items 1–3 are the natural "next sprint" — cheap, no behavior change, and close the remaining risk gaps. Items 5–8 are worth discussing with the client based on how the app is actually used day to day (e.g., do staff search by phone often? do they need true substring matching?).
