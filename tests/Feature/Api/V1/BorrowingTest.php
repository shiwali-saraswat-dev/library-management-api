<?php

declare(strict_types=1);

use App\Models\Book;
use App\Models\Borrowing;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
 * Run these against MySQL 8, not SQLite: lockForUpdate() is a no-op on SQLite and the partial
 * unique index uses a generated column. See docs/borrowings.md ("Running the tests").
 */

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
});

function makeUserWithRole(string $role, array $attributes = []): User
{
    $user = User::factory()->create(array_merge(['is_active' => true], $attributes));
    $user->assignRole($role);

    return $user;
}

function makeBook(int $copies = 3): Book
{
    return Book::factory()->create(['total_copies' => $copies, 'available_copies' => $copies]);
}

/** @return array<string, string> */
function newKey(): array
{
    return ['Idempotency-Key' => (string) Str::uuid()];
}

describe('POST /borrowings', function (): void {
    it('checks a book out for a member', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00'));
        $librarian = makeUserWithRole('librarian');
        $member = makeUserWithRole('member');
        $book = makeBook(3);

        Sanctum::actingAs($librarian);

        $this->postJson('/api/v1/borrowings', ['book_id' => $book->id, 'member_id' => $member->id], newKey())
            ->assertCreated()
            ->assertJsonStructure([
                'message',
                'data' => ['id', 'status', 'borrowed_at', 'due_at', 'returned_at', 'days_overdue', 'fine', 'book', 'member', '_links'],
                'meta' => ['request_id'],
            ])
            ->assertJsonPath('message', 'Book borrowed successfully.')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.book.id', $book->id)
            ->assertJsonPath('data.member.id', $member->id)
            ->assertJsonPath('data.due_at', CarbonImmutable::now()->addDays(14)->endOfDay()->toIso8601String())
            ->assertJsonPath('data.fine.amount', '0.00')
            ->assertHeader('Location');

        expect($book->refresh()->available_copies)->toBe(2)
            ->and(Borrowing::where('issued_by', $librarian->id)->count())->toBe(1);
    });

    it('does not let a member check books out', function (): void {
        $member = makeUserWithRole('member');
        $book = makeBook();

        Sanctum::actingAs($member);

        $this->postJson('/api/v1/borrowings', ['book_id' => $book->id, 'member_id' => $member->id], newKey())
            ->assertForbidden();

        expect(Borrowing::count())->toBe(0);
    });

    it('requires book_id and a real member', function (): void {
        Sanctum::actingAs(makeUserWithRole('librarian'));
        $staffNotMember = makeUserWithRole('admin');

        $this->postJson('/api/v1/borrowings', [], newKey())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['book_id', 'member_id']);

        $this->postJson('/api/v1/borrowings', ['book_id' => makeBook()->id, 'member_id' => $staffNotMember->id], newKey())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['member_id']);
    });

    it('refuses the last copy to a second member', function (): void {
        Sanctum::actingAs(makeUserWithRole('librarian'));
        $book = makeBook(1);
        $first = makeUserWithRole('member');
        $second = makeUserWithRole('member');

        $this->postJson('/api/v1/borrowings', ['book_id' => $book->id, 'member_id' => $first->id], newKey())->assertCreated();

        $this->postJson('/api/v1/borrowings', ['book_id' => $book->id, 'member_id' => $second->id], newKey())
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'BOOK_NOT_AVAILABLE')
            ->assertJsonStructure(['message', 'error_code', 'errors', 'meta' => ['request_id']]);

        expect($book->refresh()->available_copies)->toBe(0)
            ->and(Borrowing::count())->toBe(1);
    });

    it('refuses a second open loan of the same book for the same member', function (): void {
        Sanctum::actingAs(makeUserWithRole('librarian'));
        $book = makeBook(5);
        $member = makeUserWithRole('member');
        $payload = ['book_id' => $book->id, 'member_id' => $member->id];

        $this->postJson('/api/v1/borrowings', $payload, newKey())->assertCreated();
        $this->postJson('/api/v1/borrowings', $payload, newKey())
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'ALREADY_BORROWED');

        expect($book->refresh()->available_copies)->toBe(4);
    });

    it('enforces the active loan limit', function (): void {
        config()->set('library.max_active_loans', 2);
        Sanctum::actingAs(makeUserWithRole('librarian'));
        $member = makeUserWithRole('member');

        Borrowing::factory()->count(2)->create(['member_id' => $member->id]);

        $this->postJson('/api/v1/borrowings', ['book_id' => makeBook()->id, 'member_id' => $member->id], newKey())
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'LOAN_LIMIT_REACHED');
    });

    it('rejects inactive members', function (): void {
        Sanctum::actingAs(makeUserWithRole('librarian'));
        $inactive = makeUserWithRole('member', ['is_active' => false]);

        $this->postJson('/api/v1/borrowings', ['book_id' => makeBook()->id, 'member_id' => $inactive->id], newKey())
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'MEMBER_NOT_ELIGIBLE');
    });

    it('replays the first response when the same Idempotency-Key is retried', function (): void {
        // Adjust the header name if your IdempotencyMiddleware reads a different one.
        Sanctum::actingAs(makeUserWithRole('librarian'));
        $book = makeBook(3);
        $member = makeUserWithRole('member');
        $payload = ['book_id' => $book->id, 'member_id' => $member->id];
        $headers = newKey();

        $first = $this->postJson('/api/v1/borrowings', $payload, $headers);
        $retry = $this->postJson('/api/v1/borrowings', $payload, $headers);

        expect($first->status())->toBe(201)
            ->and($retry->json('data.id'))->toBe($first->json('data.id'))
            ->and(Borrowing::count())->toBe(1)
            ->and($book->refresh()->available_copies)->toBe(2);
    });

    it('locks the book row while checking out (regression guard for the race fix)', function (): void {
        Sanctum::actingAs(makeUserWithRole('librarian'));
        $book = makeBook(2);
        $member = makeUserWithRole('member');

        DB::enableQueryLog();
        $this->postJson('/api/v1/borrowings', ['book_id' => $book->id, 'member_id' => $member->id], newKey())->assertCreated();

        $lockingBookReads = collect(DB::getQueryLog())
            ->pluck('query')
            ->filter(fn (string $sql): bool => str_contains(strtolower($sql), 'for update') && str_contains($sql, 'books'));

        expect($lockingBookReads)->not->toBeEmpty();
    });
});

describe('POST /borrowings/{id}/return', function (): void {
    it('returns a book on time with no fine and restocks it', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00'));
        $librarian = makeUserWithRole('librarian');
        $book = makeBook(3);
        $book->update(['available_copies' => 2]);
        $loan = Borrowing::factory()->create(['book_id' => $book->id, 'due_at' => CarbonImmutable::now()->addDays(3)]);

        Sanctum::actingAs($librarian);

        $this->postJson("/api/v1/borrowings/{$loan->id}/return")
            ->assertOk()
            ->assertJsonPath('message', 'Book returned successfully.')
            ->assertJsonPath('data.status', 'returned')
            ->assertJsonPath('data.fine.amount', '0.00');

        expect($book->refresh()->available_copies)->toBe(3)
            ->and($loan->refresh()->returned_to)->toBe($librarian->id);
    });

    it('finalises the fine for a late return', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-11-15 10:00:00'));
        config()->set('library.fines.per_day_minor', 200);
        $loan = Borrowing::factory()->create(['due_at' => CarbonImmutable::parse('2026-11-10 23:59:59')]);

        Sanctum::actingAs(makeUserWithRole('librarian'));

        $this->postJson("/api/v1/borrowings/{$loan->id}/return")
            ->assertOk()
            ->assertJsonPath('data.days_overdue', 5)
            ->assertJsonPath('data.fine.amount', '10.00');

        expect($loan->refresh()->fine_minor)->toBe(1000);
    });

    it('rejects a second return and restocks only once', function (): void {
        $book = makeBook(3);
        $book->update(['available_copies' => 2]);
        $loan = Borrowing::factory()->create(['book_id' => $book->id]);
        Sanctum::actingAs(makeUserWithRole('librarian'));

        $this->postJson("/api/v1/borrowings/{$loan->id}/return")->assertOk();
        $this->postJson("/api/v1/borrowings/{$loan->id}/return")
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'ALREADY_RETURNED');

        expect($book->refresh()->available_copies)->toBe(3);
    });

    it('still accepts the return of a soft-deleted book', function (): void {
        $book = makeBook(2);
        $book->update(['available_copies' => 1]);
        $loan = Borrowing::factory()->create(['book_id' => $book->id]);
        $book->delete();
        Sanctum::actingAs(makeUserWithRole('librarian'));

        $this->postJson("/api/v1/borrowings/{$loan->id}/return")->assertOk();

        expect(Book::withTrashed()->find($book->id)->available_copies)->toBe(2);
    });

    it('does not let a member return a book', function (): void {
        $member = makeUserWithRole('member');
        $loan = Borrowing::factory()->create(['member_id' => $member->id]);
        Sanctum::actingAs($member);

        $this->postJson("/api/v1/borrowings/{$loan->id}/return")->assertForbidden();
    });
});

describe('GET /borrowings', function (): void {
    it('shows members only their own loans and staff everything', function (): void {
        $alice = makeUserWithRole('member');
        $bob = makeUserWithRole('member');
        $aliceLoan = Borrowing::factory()->create(['member_id' => $alice->id]);
        $bobLoan = Borrowing::factory()->create(['member_id' => $bob->id]);

        Sanctum::actingAs($alice);
        $this->getJson('/api/v1/borrowings')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $aliceLoan->id);

        // ?member_id= cannot widen a member's scope.
        $this->getJson('/api/v1/borrowings?member_id='.$bob->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $aliceLoan->id);
        $this->getJson("/api/v1/borrowings/{$bobLoan->id}")->assertForbidden();
        $this->getJson("/api/v1/borrowings/{$aliceLoan->id}")->assertOk();

        Sanctum::actingAs(makeUserWithRole('librarian'));
        $this->getJson('/api/v1/borrowings')->assertOk()->assertJsonCount(2, 'data');
    });

    it('filters by status', function (): void {
        Sanctum::actingAs(makeUserWithRole('admin'));
        $overdue = Borrowing::factory()->overdue(3)->create();
        $returned = Borrowing::factory()->returned()->create();
        $active = Borrowing::factory()->create();

        $ids = fn (string $status): array => collect($this->getJson("/api/v1/borrowings?status={$status}")->json('data'))
            ->pluck('id')->all();

        expect($ids('overdue'))->toBe([$overdue->id])
            ->and($ids('returned'))->toBe([$returned->id])
            ->and($ids('active'))->toBe([$active->id]);
    });

    it('paginates with a cursor', function (): void {
        Sanctum::actingAs(makeUserWithRole('admin'));
        Borrowing::factory()->count(3)->create();

        $page1 = $this->getJson('/api/v1/borrowings?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.has_more', true);

        $cursor = $page1->json('meta.next_cursor');
        expect($cursor)->not->toBeNull();

        $page2 = $this->getJson('/api/v1/borrowings?per_page=2&cursor='.urlencode($cursor))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.next_cursor', null);

        expect(array_intersect(
            collect($page1->json('data'))->pluck('id')->all(),
            collect($page2->json('data'))->pluck('id')->all(),
        ))->toBeEmpty();
    });

    it('requires authentication', function (): void {
        $this->getJson('/api/v1/borrowings')->assertUnauthorized();
    });
});
