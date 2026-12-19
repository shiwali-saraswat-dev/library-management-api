<?php

declare(strict_types=1);

use App\Models\Borrowing;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    configureLibrary();
    $this->librarian = actingAsRole('librarian');
});

function postCheckout(mixed $test, int $bookId, int $memberId, ?string $key = null): Illuminate\Testing\TestResponse
{
    return $test->postJson('/api/v1/borrowings', ['book_id' => $bookId, 'member_id' => $memberId], idempotencyHeaders($key));
}

it('checks a book out and returns the full borrowing resource', function (): void {
    $book = bookWithCopies(2, 2);
    $member = memberUser();

    $response = postCheckout($this, $book->id, $member->id)
        ->assertCreated()
        ->assertJsonStructure([
            'message',
            'data' => ['id', 'status', 'borrowed_at', 'due_at', 'returned_at', 'days_overdue',
                'fine' => ['amount', 'currency', 'calculated_at'],
                'book' => ['id', 'isbn', 'title'],
                'member' => ['id', 'name', 'email'],
                'issued_by' => ['id', 'name'],
                '_links' => ['self', 'return'],
            ],
            'meta' => ['request_id'],
        ])
        ->assertJsonPath('message', 'Book borrowed successfully.')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.fine.amount', '0.00')
        ->assertJsonPath('data.member.id', $member->id)
        ->assertJsonPath('data.issued_by.id', $this->librarian->id);

    $id = $response->json('data.id');
    $response->assertHeader('Location', route('borrowings.show', $id));

    $this->assertDatabaseHas('borrowings', [
        'id' => $id, 'book_id' => $book->id, 'member_id' => $member->id,
        'issued_by' => $this->librarian->id, 'returned_at' => null, 'fine_minor' => 0,
    ]);
    expect($book->fresh()->available_copies)->toBe(1);
});

it('sets the due date to the end of the day, loan_days from now', function (): void {
    $response = postCheckout($this, bookWithCopies()->id, memberUser()->id)->assertCreated();

    $due = Borrowing::findOrFail($response->json('data.id'))->due_at;

    expect($due->toDateTimeString())->toBe(CarbonImmutable::now()->addDays(14)->endOfDay()->toDateTimeString());
});

it('lets every staff role check out', function (string $role): void {
    actingAsRole($role);

    postCheckout($this, bookWithCopies()->id, memberUser()->id)->assertCreated();
})->with(['owner', 'admin', 'librarian']);

it('forbids members and leaves stock untouched', function (): void {
    actingAsRole('member');
    $book = bookWithCopies(1, 1);

    postCheckout($this, $book->id, memberUser()->id)->assertForbidden()->assertJsonStructure(ERROR_ENVELOPE);

    expect(Borrowing::count())->toBe(0)->and($book->fresh()->available_copies)->toBe(1);
});

it('is authorised before it is validated, so a forbidden caller learns nothing about the rules', function (): void {
    actingAsRole('member');

    $this->postJson('/api/v1/borrowings', [], idempotencyHeaders())->assertForbidden();
});

it('validates the payload', function (array $payload, array $errorFields): void {
    $this->postJson('/api/v1/borrowings', $payload, idempotencyHeaders())
        ->assertUnprocessable()
        ->assertJsonStructure(ERROR_ENVELOPE)
        ->assertJsonPath('error_code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors($errorFields, 'errors');
})->with([
    'empty body' => [[], ['book_id', 'member_id']],
    'non-integer ids' => [['book_id' => 'x', 'member_id' => 'y'], ['book_id', 'member_id']],
    'unknown book' => [['book_id' => 999999, 'member_id' => 1], ['book_id']],
]);

it('rejects a soft-deleted book', function (): void {
    $book = bookWithCopies();
    $book->delete();

    postCheckout($this, $book->id, memberUser()->id)->assertUnprocessable()->assertJsonValidationErrors('book_id', 'errors');
});

it('rejects a user who is not a member (staff accounts cannot borrow)', function (): void {
    $staff = userWithRole('admin');

    postCheckout($this, bookWithCopies()->id, $staff->id)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('member_id', 'errors');
});

it('rejects an inactive member with MEMBER_NOT_ELIGIBLE', function (): void {
    $book = bookWithCopies();
    $member = memberUser(['is_active' => false]);

    postCheckout($this, $book->id, $member->id)
        ->assertUnprocessable()
        ->assertJsonStructure(ERROR_ENVELOPE)
        ->assertJsonPath('error_code', 'MEMBER_NOT_ELIGIBLE');

    expect(Borrowing::count())->toBe(0)->and($book->fresh()->available_copies)->toBe(1);
});

it('answers 409 BOOK_NOT_AVAILABLE when no copy is left', function (): void {
    $book = bookWithCopies(0, 1);

    postCheckout($this, $book->id, memberUser()->id)
        ->assertConflict()
        ->assertJsonStructure(ERROR_ENVELOPE)
        ->assertJsonPath('error_code', 'BOOK_NOT_AVAILABLE');

    expect(Borrowing::count())->toBe(0)->and($book->fresh()->available_copies)->toBe(0);
});

it('answers 409 ALREADY_BORROWED when the member already holds this book', function (): void {
    $book = bookWithCopies(2, 3);
    $member = memberUser();
    Borrowing::factory()->create(['book_id' => $book->id, 'member_id' => $member->id]);

    postCheckout($this, $book->id, $member->id)
        ->assertConflict()
        ->assertJsonPath('error_code', 'ALREADY_BORROWED');

    expect($book->fresh()->available_copies)->toBe(2);
});

it('allows borrowing a book again after returning it', function (): void {
    $book = bookWithCopies(1, 1);
    $member = memberUser();
    Borrowing::factory()->returned()->create(['book_id' => $book->id, 'member_id' => $member->id]);

    postCheckout($this, $book->id, $member->id)->assertCreated();
});

it('answers 409 LOAN_LIMIT_REACHED at max_active_loans', function (): void {
    config()->set('library.max_active_loans', 2);
    $member = memberUser();
    Borrowing::factory()->count(2)->create(['member_id' => $member->id]);

    postCheckout($this, bookWithCopies()->id, $member->id)
        ->assertConflict()
        ->assertJsonPath('error_code', 'LOAN_LIMIT_REACHED');
});

it('does not count returned loans towards the limit', function (): void {
    config()->set('library.max_active_loans', 1);
    $member = memberUser();
    Borrowing::factory()->returned()->create(['member_id' => $member->id]);

    postCheckout($this, bookWithCopies()->id, $member->id)->assertCreated();
});

it('gives the last copy to exactly one of two members and never goes negative', function (): void {
    $book = bookWithCopies(1, 1);

    postCheckout($this, $book->id, memberUser()->id)->assertCreated();
    postCheckout($this, $book->id, memberUser()->id)->assertConflict()->assertJsonPath('error_code', 'BOOK_NOT_AVAILABLE');

    expect(Borrowing::count())->toBe(1)->and($book->fresh()->available_copies)->toBe(0);
});

it('replays the original response for a retried Idempotency-Key and borrows only once', function (): void {
    $book = bookWithCopies(3, 3);
    $member = memberUser();
    $key = (string) Illuminate\Support\Str::uuid();

    $first = postCheckout($this, $book->id, $member->id, $key)->assertCreated();
    $second = postCheckout($this, $book->id, $member->id, $key);

    expect($second->status())->toBe(201)
        ->and($second->json('data.id'))->toBe($first->json('data.id'))
        ->and(Borrowing::count())->toBe(1)
        ->and($book->fresh()->available_copies)->toBe(2);
});

it('treats a different Idempotency-Key as a new attempt', function (): void {
    $book = bookWithCopies(3, 3);
    $member = memberUser();

    postCheckout($this, $book->id, $member->id)->assertCreated();
    postCheckout($this, $book->id, $member->id)->assertConflict()->assertJsonPath('error_code', 'ALREADY_BORROWED');
});
