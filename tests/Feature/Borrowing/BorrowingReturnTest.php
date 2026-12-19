<?php

declare(strict_types=1);

use App\Models\Borrowing;

beforeEach(function (): void {
    configureLibrary();
    $this->librarian = actingAsRole('librarian');
});

it('closes the loan, restores stock and records who took it back', function (): void {
    $book = bookWithCopies(0, 1);
    $loan = Borrowing::factory()->create(['book_id' => $book->id]);

    $this->postJson("/api/v1/borrowings/{$loan->id}/return")
        ->assertOk()
        ->assertJsonPath('message', 'Book returned successfully.')
        ->assertJsonPath('data.status', 'returned')
        ->assertJsonPath('data.fine.amount', '0.00')
        ->assertJsonMissingPath('data._links.return');

    $loan->refresh();
    expect($loan->returned_at)->not->toBeNull()
        ->and($loan->returned_to)->toBe($this->librarian->id)
        ->and($loan->fine_minor)->toBe(0)
        ->and($book->fresh()->available_copies)->toBe(1);
});

it('finalises the fine for a late return', function (): void {
    $book = bookWithCopies(0, 1);
    $loan = Borrowing::factory()->overdue(3)->create(['book_id' => $book->id]);

    $this->postJson("/api/v1/borrowings/{$loan->id}/return")
        ->assertOk()
        ->assertJsonPath('data.days_overdue', 3)
        ->assertJsonPath('data.fine.amount', '6.00')
        ->assertJsonPath('data.fine.currency', 'INR');

    expect($loan->refresh()->fine_minor)->toBe(600)->and($loan->fine_calculated_at)->not->toBeNull();
});

it('caps a very late fine at the configured maximum', function (): void {
    config()->set('library.fines.max_minor', 500);
    $loan = Borrowing::factory()->overdue(40)->create();

    $this->postJson("/api/v1/borrowings/{$loan->id}/return")->assertOk()->assertJsonPath('data.fine.amount', '5.00');
});

it('charges nothing for a return on the due date itself', function (): void {
    $loan = Borrowing::factory()->create(['due_at' => now()->endOfDay()]);

    $this->postJson("/api/v1/borrowings/{$loan->id}/return")->assertOk()->assertJsonPath('data.fine.amount', '0.00');
});

it('answers 409 ALREADY_RETURNED on a second return and restocks only once', function (): void {
    $book = bookWithCopies(0, 1);
    $loan = Borrowing::factory()->create(['book_id' => $book->id]);

    $this->postJson("/api/v1/borrowings/{$loan->id}/return")->assertOk();
    $this->postJson("/api/v1/borrowings/{$loan->id}/return")
        ->assertConflict()
        ->assertJsonStructure(ERROR_ENVELOPE)
        ->assertJsonPath('error_code', 'ALREADY_RETURNED');

    expect($book->fresh()->available_copies)->toBe(1);
});

it('never lets available_copies exceed total_copies', function (): void {
    $book = bookWithCopies(2, 2); // inconsistent on purpose: an open loan but a full shelf
    $loan = Borrowing::factory()->create(['book_id' => $book->id]);

    $this->postJson("/api/v1/borrowings/{$loan->id}/return")->assertOk();

    expect($book->fresh()->available_copies)->toBe(2);
});

it('still accepts the return of a book that was soft-deleted meanwhile', function (): void {
    $book = bookWithCopies(0, 1);
    $loan = Borrowing::factory()->create(['book_id' => $book->id]);
    $book->delete();

    $this->postJson("/api/v1/borrowings/{$loan->id}/return")->assertOk();

    expect($loan->fresh()->returned_at)->not->toBeNull();
});

it('forbids a member from returning, even their own loan', function (): void {
    $member = actingAsRole('member');
    $loan = Borrowing::factory()->create(['member_id' => $member->id]);

    $this->postJson("/api/v1/borrowings/{$loan->id}/return")->assertForbidden()->assertJsonStructure(ERROR_ENVELOPE);

    expect($loan->fresh()->returned_at)->toBeNull();
});

it('returns 404 for an unknown borrowing', function (): void {
    $this->postJson('/api/v1/borrowings/999999/return')->assertNotFound()->assertJsonStructure(ERROR_ENVELOPE);
});

it('shows the nightly-calculated fine on an open overdue loan', function (): void {
    $member = memberUser();
    $loan = Borrowing::factory()->overdue(4)->create(['member_id' => $member->id]);

    $this->artisan('library:calculate-fines --sync')->assertSuccessful();

    Laravel\Sanctum\Sanctum::actingAs($member, [], 'sanctum');
    $this->getJson("/api/v1/borrowings/{$loan->id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'overdue')
        ->assertJsonPath('data.fine.amount', '8.00')
        ->assertJsonPath('data.days_overdue', 4);
});

it('keeps a finalised fine when the nightly job runs afterwards', function (): void {
    $loan = Borrowing::factory()->overdue(3)->create();

    $this->postJson("/api/v1/borrowings/{$loan->id}/return")->assertOk();
    $this->travelTo(now()->addDays(10));
    $this->artisan('library:calculate-fines --sync')->assertSuccessful();

    expect($loan->refresh()->fine_minor)->toBe(600);
});
