# Engagement Recap: Kangaroo Corp Customer CRM

**Date:** 2026-07-02

Full recap of the work done on this project, for reference when explaining the engagement to others. See also [`search-performance-fix.md`](search-performance-fix.md) and [`bug-fixes-and-recommendations.md`](bug-fixes-and-recommendations.md) for the detailed technical write-ups this recap summarizes.

## Starting point
A fresh Laravel 12 skeleton app with one custom feature: a `customers` table (name, email, phone, company, status) and a basic CRUD `CustomerController` — no auth, no tests beyond Laravel's boilerplate. The client (Kangaroo Corp) had ~1.1M customer rows and reported the search feature had become very slow.

---

## Phase 1 — Local hosting setup (Herd)

No files changed here — infrastructure only:
- Installed the project's Composer/npm dependencies, generated the app key, built Vite assets
- Linked the project to **Laravel Herd** as `kangaroo-corp-toy-project.test`

## Phase 2 — Database infrastructure (MySQL)

The app shipped defaulting to SQLite, but the client's `mock-db-fake-data.zip` (41MB, ~1.1M-row MySQL dump) needed a real MySQL server. Herd's built-in DB services require Herd Pro (not licensed on this machine), so:
- Installed **MySQL 8.4.9** via `winget`
- Initialized the data directory, set a root password, created the `kangaroo_corp` database
- Registered it as the **`MySQL84` Windows service** (persists across reboots — not a throwaway background process)
- Repointed `.env` (`DB_CONNECTION=mysql`, host/port/database/credentials) and re-ran migrations
- Imported the client's dump: **1,116,001 customer rows** loaded successfully

## Phase 3 — Diagnosing the slow search (the client's actual complaint)

Investigated `CustomerController::index()`, ruling out the usual suspects first: results were already paginated (`->paginate(10)`), and there was no N+1 (no eager-loaded relations). The real cause:

- `SHOW INDEX FROM customers` → only the `PRIMARY` key on `id`. Nothing on `name`/`email`/`phone`/`company`.
- The query ran four `orWhere('col', 'LIKE', "%term%")` clauses — a **leading wildcard**, which can never use a B-tree index.
- `EXPLAIN` confirmed it: `type: ALL`, `key: NULL`, `rows: 1,104,699`, plus `Using filesort` (unindexed `created_at` sort).
- Measured baseline: **~0.96s** query time, **~2.0s** end-to-end per search request.

## Phase 4 — The performance fix

**File added:** `database/migrations/2026_07_02_063249_add_fulltext_index_to_customers_table.php`
Adds a composite `FULLTEXT` index on `(name, email, phone, company)`. This is the *first* FULLTEXT index on this InnoDB table, so MySQL had to rebuild the table internally (adds a hidden `FTS_DOC_ID` column) — took ~4m31s, one-time cost, no data loss.

**File modified:** `app/Http/Controllers/CustomerController.php`
Replaced the `LIKE` chain with `MATCH(name, email, phone, company) AGAINST (? IN BOOLEAN MODE)`, and changed sort from `latest()` (`created_at`, unindexed) to `orderByDesc('id')` to also drop the filesort.

**Result:** `EXPLAIN` now shows `type: fulltext` using the new index. Realistic search benchmark: **1.44s → 0.0019s** at the DB level (**~740x**), **~2.0s → 0.069s** end-to-end.

**Trade-off documented:** FULLTEXT matches whole words/prefixes, not arbitrary substrings — a search for `"oe"` no longer matches `"Doe"` mid-word. This is inherent to making search indexable at this scale, not a bug.

## Phase 5 — Follow-up codebase scan (found more issues)

A dedicated scan of `app/`, `routes/`, `resources/views/`, `database/`, `tests/` turned up:

| # | Finding | Severity |
|---|---|---|
| 1 | `CustomerController::destroy()` never called `->delete()` — "Delete" showed a success message but the record stayed in the DB | Critical bug |
| 2 | The search fix above had a **regression**: sanitizing search input stripped symbols without preserving word boundaries, so full email addresses and punctuated phone numbers returned zero results | Critical bug (self-introduced, caught before shipping) |
| 3 | No authentication/authorization on any customer route — the CRM is fully open | Security gap (deferred — business decision) |
| 4 | No unique constraint on `email` — 4 duplicate rows already exist in the live data | Data integrity gap (deferred — business decision) |
| 5 | `store()`/`update()` had identical duplicated validation rules | Code quality |
| 6 | Zero automated test coverage for the customer feature | Testing gap |

## Phase 6 — Fixes applied

**`app/Http/Controllers/CustomerController.php` (destroy fix):**
Added the missing `$customer->delete();` call. Verified live: created a throwaway row, submitted a real `DELETE` HTTP request, confirmed the row was actually gone from the database afterward.

**`app/Http/Controllers/CustomerController.php` (search regression fix):**
Rewrote the tokenizer to split on the same word boundaries MySQL's FULLTEXT parser uses (`preg_split('/[^\p{L}\p{N}]+/u', ...)`) instead of just stripping select symbols. During verification, discovered a *second*, non-obvious bug: MySQL's default InnoDB FULLTEXT **stopword list** excludes common short words — including `"com"` — from the index entirely, so requiring it as a mandatory search term guaranteed zero matches for *any* `.com` email. Added a `FULLTEXT_STOPWORDS` constant (matching `INFORMATION_SCHEMA.INNODB_FT_DEFAULT_STOPWORD`) to filter these out before building the query. Verified live: full email search, punctuated phone search, plain name search, and multi-word search all now return correct results.

**Files added:** `app/Http/Requests/StoreCustomerRequest.php`, `app/Http/Requests/UpdateCustomerRequest.php`
**File modified:** `app/Http/Controllers/CustomerController.php` (store/update refactor)
Extracted the duplicated validation rules into these two FormRequest classes. Verified both endpoints still work via real HTTP form submissions (create + update) post-refactor.

**Deferred, not implemented** (flagged as recommendations, require business/product decisions):
- No auth on customer routes
- No unique email constraint
- Test coverage — attempted, but blocked on a real technical constraint: the test suite's `phpunit.xml` forces SQLite in-memory, and Laravel's SQLite grammar has no `fullText()` implementation at all (`RuntimeException: This database driver does not support fulltext index creation`), which would break migrations for the *entire* suite. Fixing this requires either guarding the migration to no-op on non-MySQL connections, or pointing the whole test suite at a real MySQL test database — both are infra decisions, presented to the user, who chose to defer.

## Phase 7 — UI polish

**File modified:** `resources/views/customers/index.blade.php`
The "No customers found." empty state used a plain inline text link ("Add your first customer."). Changed it to put the message on its own line, followed by a primary button (matching the header's "+ Add Customer" button styling) with a `+` icon.

## Phase 8 — Documentation

**Files added:**
- `docs/search-performance-fix.md` — full diagnosis writeup: EXPLAIN output, before/after benchmarks, the fix, and initial recommendations (buffer pool tuning, slow query log, etc.)
- `docs/bug-fixes-and-recommendations.md` — the second-pass scan findings, the destroy fix, the search regression (including the stopword root-cause story), the FormRequest refactor, and the deferred items (auth, unique email, test coverage)

## Phase 9 — Version control & PR

Also added: **`package-lock.json`** (existed via `npm install` but was never committed — added for reproducible installs).

Organized all of the above into **6 conventional commits** on a new branch (not directly on `main`):

```
1a4f94b fix(customers): actually delete customer record in destroy()
538ec48 fix(search): replace full table scan with FULLTEXT search on customers
3fa6abe refactor(customers): extract validation into form request classes
e2742fd feat(ui): replace empty-state link with a primary Add Customer button
9b1c778 docs: add search performance and bug-fix write-ups
5a6353f chore: add package-lock.json for reproducible npm installs
```

Since the authenticated account (`rpbaguio`) didn't have write access to the upstream repo (`agwidarsito/kangaroo-corp-toy-project`), forked it, pushed the branch there, and opened the PR cross-fork:

**PR: https://github.com/agwidarsito/kangaroo-corp-toy-project/pull/2**

**Deliberately excluded from commits:** `.claude/settings.local.json` — local Claude Code tool-permission config specific to this machine (contains the local username and session temp paths), not application code.
