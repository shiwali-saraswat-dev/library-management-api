# Borrowings (Phase 4)

Lending and returning books, with fines. Staff check books out **on behalf of** members; members can only
look at their own loans.

## Endpoints

| Method | Path | Who | Notes |
|---|---|---|---|
| `POST` | `/borrowings` | owner, admin, librarian | Requires `Idempotency-Key`. `201` + `Location`. |
| `GET` | `/borrowings` | staff: all, member: own | Cursor pagination, filters below. |
| `GET` | `/borrowings/{id}` | staff, or the member it belongs to | |
| `POST` | `/borrowings/{id}/return` | owner, admin, librarian | Finalises the fine and restocks the copy. |

List filters: `search` (book title/ISBN, member name/email), `status` (`active`, `overdue`, `returned`),
`member_id` (staff), `book_id`, `sort_by`, `sort_dir`, `per_page`, `cursor`.

There is deliberately no `DELETE`: a loan is a ledger record. It is closed by returning it.

## Business rules (`config/library.php`)

- Loan period `LIBRARY_LOAN_DAYS` (14); a loan is due at the **end of** the due day.
- At most `LIBRARY_MAX_ACTIVE_LOANS` (5) open loans per member; one open loan per member per book.
- Inactive members cannot borrow. A member is a user with the `member` role.
- Fine = whole calendar days overdue (after an optional grace period) x `LIBRARY_FINE_PER_DAY_MINOR`,
  capped at `LIBRARY_FINE_MAX_MINOR`. Money is **integer minor units** (paise), never floats.

Error codes: `BOOK_NOT_AVAILABLE`, `ALREADY_BORROWED`, `LOAN_LIMIT_REACHED` (409),
`MEMBER_NOT_ELIGIBLE` (422), `ALREADY_RETURNED` (409).

## Concurrency design

Problem: two librarians check out the last copy at the same moment. Both read `available_copies = 1`,
both succeed, the count goes to -1.

1. **Pessimistic locking.** Checkout runs in `DB::transaction()` and starts with
   `Book::lockForUpdate()`. The second request waits on that row, then re-reads the committed count and
   gets `BOOK_NOT_AVAILABLE`. The member row is locked next so one member cannot race past the loan limit.
2. **One global lock order** (book, then member / borrowing) so transactions can never deadlock each other;
   `attempts: 3` retries the rare deadlock MySQL still reports.
3. **Database backstop.** `borrowings` has a virtual column `is_open` (1 while open, NULL once returned)
   inside a unique index with `(book_id, member_id)`. MySQL treats NULLs as distinct, so this is a partial
   unique index: even a bug in the application code cannot create two open loans of the same book.
4. **Atomic stock update.** `$book->decrement()` compiles to `available_copies = available_copies - 1` under the lock.
5. **Re-check under the lock on return**, so two simultaneous returns only restock once.

Locking and idempotency solve different problems. The lock protects against *different* requests racing
(different keys); the `Idempotency-Key` protects against the *same* request being repeated (timeout, retry,
double click).

## Idempotent checkout

`POST /borrowings` reuses `IdempotencyMiddleware`. A retry with the same key replays the first response
instead of creating a second loan.

## Fines pipeline (scheduler, queue, worker)

```
Scheduler (daily 00:30)  ->  library:calculate-fines  ->  RecalculateFinesJob x N  ->  queue workers
```

- The command finds open, overdue loans with `chunkById` and dispatches one job per chunk, all calculated
  **as of the same instant**. It does almost no work itself.
- The job is retryable (`tries = 3`, backoff 10s / 60s / 5min) and **idempotent**: the fine is computed
  from (due date, as-of date), never "add one day", and written with a conditional
  `UPDATE ... WHERE returned_at IS NULL`, so it can never overwrite the final fine of a loan returned meanwhile.
- On return, the fine is calculated once and finalised.
- `--sync` runs the work inline; `--chunk=` sets the batch size.

## Cache note

Book responses are cached and expose `available_copies`. Checkout and return bump the shared
`BooksCache` version after commit so catalogue reads never show stale stock.

## Running the tests

Use a MySQL 8 test database, not SQLite: `lockForUpdate()` is a no-op on SQLite and the partial unique
index relies on a generated column.

```bash
composer test
php artisan l5-swagger:generate
```

## Trade-offs and next steps

- Fines refresh nightly; `fine.calculated_at` tells the client how fresh the number is.
- Not included yet: reservations (hold for a title with no free copy), renewals, fine payment / waiver,
  blocking checkout for members with unpaid fines, overdue notifications.
