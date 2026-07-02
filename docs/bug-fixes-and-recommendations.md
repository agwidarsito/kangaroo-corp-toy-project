# Codebase Scan: Bug Fixes & Recommendations

**Date:** 2026-07-02

Follow-up to [`search-performance-fix.md`](search-performance-fix.md). A full scan of `app/`, `routes/`, `resources/views/`, `database/`, and `tests/` turned up one critical bug, one regression introduced by the earlier search fix, and several enhancement opportunities. This document covers what was fixed, what was verified, and what's deliberately left open for a judgment call.

## Fixed and verified

### 1. `CustomerController::destroy()` didn't delete anything
`app/Http/Controllers/CustomerController.php` — the method resolved the `Customer` via route binding but never called `->delete()` on it, only redirected with a "Customer deleted successfully" flash message. Staff clicking Delete saw a success message while the record stayed in the database.

**Fix:** added `$customer->delete();`.

**Verified:** created a throwaway test row, submitted a real `DELETE` request through the running app, confirmed the row count for that ID dropped to zero afterward.

### 2. Search regression from the FULLTEXT fix (introduced by the earlier performance fix, caught during this scan)
The sanitizer built for the `MATCH...AGAINST` boolean-mode query stripped a fixed set of symbols (`+ - > < ( ) ~ * " @`) but didn't split the input into separate words — so multi-part terms glued together incorrectly:
- Searching a full email like `thalvorson@example.com` collapsed into a single malformed token and matched zero rows, even though the customer existed.
- Searching a punctuated phone number like `+1-206-512-2684` had the same problem.

**Root cause investigation surfaced a second, non-obvious issue:** MySQL's default InnoDB FULLTEXT stopword list excludes common short words — including `"com"` — from the index entirely. Even after fixing the tokenization to split on word boundaries, requiring `"com"` as a mandatory search term returned zero results for **any** `.com` email address, because that word is never indexed no matter how the table is populated.

**Fix:** rewrote the tokenizer to split on the same word boundaries MySQL's own FULLTEXT parser uses (`preg_split('/[^\p{L}\p{N}]+/u', ...)`), and added a filter that drops both (a) words shorter than `innodb_ft_min_token_size` (3 characters) and (b) MySQL's default stopwords (`a, about, an, are, ..., www` — see `CustomerController::FULLTEXT_STOPWORDS`) before building the mandatory (`+word*`) boolean-mode terms.

**Verified live:**
| Search term | Before | After |
|---|---|---|
| Full email (`thalvorson@example.com`) | 0 results (bug) | Correct match |
| Punctuated phone (`+1-206-512-2684`) | 0 results (bug) | Correct match |
| Plain name (`Bailey`) | Working | Still working |
| Multi-word name (`Lue Bailey`) | Working | Still working |

### 5. Duplicated validation rules (cleanup)
`store()` and `update()` had identical inline `$request->validate([...])` blocks. Extracted into `App\Http\Requests\StoreCustomerRequest` and `App\Http\Requests\UpdateCustomerRequest`. Both endpoints re-verified via real HTTP submissions (create + update) after the change — behavior unchanged, just de-duplicated.

### 6. Test coverage — attempted, blocked on an infra decision
Tried to add feature tests for the CRUD/search behavior above (to guard against exactly this kind of regression in the future). Hit a hard blocker: the project's `phpunit.xml` runs tests against SQLite in-memory, but:
- The FULLTEXT index migration (`$table->fullText(...)`) has no SQLite implementation in Laravel — running it under the test suite throws `RuntimeException: This database driver does not support fulltext index creation`, which would break migrations for the *entire* test suite, not just search tests.
- Even with that worked around, the search query's raw `MATCH(...) AGAINST(...) IN BOOLEAN MODE` SQL is MySQL-only and can't run under SQLite at all.

Presented three options (guard the migration to no-op on non-MySQL + CRUD-only tests; point the whole suite at a real MySQL test database; skip for now). **Decision: skip test coverage for now.** This means the `destroy()` bug fixed above — and the search regression — currently have no automated regression guard. Flagging this clearly since it's a real gap, not an oversight.

## Deferred — bigger judgment calls, not implemented

These were found during the scan but require a product/business decision rather than a code fix, so they were intentionally left untouched:

### 3. No authentication or authorization on any customer route
There is no auth middleware, no policies, nothing gating `/customers*` in `routes/web.php`. Anyone with network access to the site can view, create, and edit customer PII (name, email, phone, company) with zero login. This is a real client's customer database — worth a decision on what auth model (simple Laravel auth, SSO, IP allowlist, etc.) fits how staff actually access this app before it goes beyond local/internal use.

### 4. No uniqueness constraint or validation on email
Neither the migration nor the `store()`/`update()` validation enforces a unique email. Confirmed live: 4 existing rows already share the email `thalvorson@example.com`. This may be intentional (e.g., a shared company inbox used by multiple contacts) or may be a data quality gap — needs a business-rules answer, not a code guess.

## Recommendation

Given the destroy() bug and the search regression both happened without any test catching them, revisiting the test coverage decision (item 6) — even just the low-cost SQLite-with-guarded-migration option for CRUD tests — would meaningfully reduce the risk of this class of bug recurring silently.
