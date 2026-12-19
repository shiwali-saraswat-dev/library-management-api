<?php

declare(strict_types=1);

use App\Models\Borrowing;
use Carbon\CarbonImmutable;

beforeEach(fn () => configureLibrary());

it('shows staff every borrowing and a member only their own', function (): void {
    $member = memberUser();
    $mine = Borrowing::factory()->create(['member_id' => $member->id]);
    $theirs = Borrowing::factory()->create(['member_id' => memberUser()->id]);

    actingAsRole('librarian');
    $this->getJson('/api/v1/borrowings')->assertOk()->assertJsonCount(2, 'data');

    Laravel\Sanctum\Sanctum::actingAs($member, [], 'sanctum');
    $this->getJson('/api/v1/borrowings')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $mine->id)
        ->assertJsonMissing(['id' => $theirs->id]);
});

it('never lets a member widen their scope with ?member_id=', function (): void {
    $member = actingAsRole('member');
    $mine = Borrowing::factory()->create(['member_id' => $member->id]);
    $other = memberUser();
    Borrowing::factory()->create(['member_id' => $other->id]);

    $this->getJson('/api/v1/borrowings?member_id='.$other->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $mine->id);
});

it('lets staff filter by member and by book', function (): void {
    actingAsRole('librarian');
    $member = memberUser();
    $wanted = Borrowing::factory()->create(['member_id' => $member->id]);
    Borrowing::factory()->create();

    $this->getJson('/api/v1/borrowings?member_id='.$member->id)
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $wanted->id);

    $this->getJson('/api/v1/borrowings?book_id='.$wanted->book_id)
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $wanted->id);
});

it('filters by status', function (): void {
    actingAsRole('librarian');
    $active = Borrowing::factory()->create();
    $overdue = Borrowing::factory()->overdue(2)->create();
    $returned = Borrowing::factory()->overdue(2)->returned()->create();

    $ids = fn (string $status): array => collect($this->getJson('/api/v1/borrowings?status='.$status)->assertOk()->json('data'))
        ->pluck('id')->all();

    expect($ids('active'))->toBe([$active->id])
        ->and($ids('overdue'))->toBe([$overdue->id])
        ->and($ids('returned'))->toBe([$returned->id]);
});

it('searches by book title, ISBN, member name and member email', function (): void {
    actingAsRole('librarian');
    $book = bookWithCopies(1, 1, ['title' => 'Dune Messiah']);
    $member = memberUser(['name' => 'Zoya Quill', 'email' => 'zoya.quill@example.com']);
    $loan = Borrowing::factory()->create(['book_id' => $book->id, 'member_id' => $member->id]);
    Borrowing::factory()->create();

    foreach (['Dune Mess', $book->isbn, 'Zoya Quill', 'zoya.quill@'] as $term) {
        $this->getJson('/api/v1/borrowings?search='.urlencode((string) $term))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $loan->id);
    }
});

it('treats LIKE wildcards in the search term literally', function (): void {
    actingAsRole('librarian');
    Borrowing::factory()->count(2)->create();

    $this->getJson('/api/v1/borrowings?search='.urlencode('%%'))->assertOk()->assertJsonCount(0, 'data');
});

it('sorts by the requested column and direction', function (): void {
    actingAsRole('librarian');
    $older = Borrowing::factory()->create(['borrowed_at' => CarbonImmutable::now()->subDays(5)]);
    $newer = Borrowing::factory()->create(['borrowed_at' => CarbonImmutable::now()->subDay()]);

    $this->getJson('/api/v1/borrowings?sort_by=borrowed_at&sort_dir=asc')
        ->assertOk()->assertJsonPath('data.0.id', $older->id)->assertJsonPath('data.1.id', $newer->id);

    $this->getJson('/api/v1/borrowings?sort_by=borrowed_at&sort_dir=desc')
        ->assertOk()->assertJsonPath('data.0.id', $newer->id);
});

it('paginates with a cursor and never repeats or skips a row', function (): void {
    actingAsRole('librarian');
    Borrowing::factory()->count(5)->create(['borrowed_at' => CarbonImmutable::now()->subDay()]); // identical sort values

    $seen = [];
    $url = '/api/v1/borrowings?per_page=2';

    do {
        $page = $this->getJson($url)->assertOk()->assertJsonStructure([
            'data', 'meta' => ['per_page', 'next_cursor', 'prev_cursor', 'has_more', 'request_id'],
        ]);

        $seen = [...$seen, ...collect($page->json('data'))->pluck('id')->all()];
        $cursor = $page->json('meta.next_cursor');
        $url = '/api/v1/borrowings?per_page=2&cursor='.urlencode((string) $cursor);
    } while ($page->json('meta.has_more') === true);

    expect($seen)->toHaveCount(5)->and(array_unique($seen))->toHaveCount(5);
});

it('rejects invalid query parameters with 422', function (string $query, string $field): void {
    actingAsRole('librarian');

    $this->getJson('/api/v1/borrowings?'.$query)
        ->assertUnprocessable()
        ->assertJsonStructure(ERROR_ENVELOPE)
        ->assertJsonValidationErrors($field, 'errors');
})->with([
    'unknown status' => ['status=lost', 'status'],
    'unknown sort column' => ['sort_by=password', 'sort_by'],
    'unknown direction' => ['sort_dir=sideways', 'sort_dir'],
    'per_page too large' => ['per_page=101', 'per_page'],
    'per_page zero' => ['per_page=0', 'per_page'],
    'search too short' => ['search=a', 'search'],
    'member_id not a number' => ['member_id=abc', 'member_id'],
]);

it('shapes each item with a fine block, status and role-aware _links', function (): void {
    $member = actingAsRole('member');
    Borrowing::factory()->overdue(3)->create(['member_id' => $member->id]);

    $this->getJson('/api/v1/borrowings')
        ->assertOk()
        ->assertJsonStructure(['data' => [['id', 'status', 'borrowed_at', 'due_at', 'returned_at', 'days_overdue',
            'fine' => ['amount', 'currency', 'calculated_at'], 'book', 'member', 'issued_by', '_links' => ['self']]]])
        ->assertJsonPath('data.0.status', 'overdue')
        ->assertJsonPath('data.0.days_overdue', 3)
        ->assertJsonPath('data.0.fine.currency', 'INR')
        ->assertJsonMissingPath('data.0._links.return'); // members cannot return books
});

it('offers the return link to staff on open loans only', function (): void {
    actingAsRole('librarian');
    $open = Borrowing::factory()->create();
    $closed = Borrowing::factory()->returned()->create();

    $this->getJson("/api/v1/borrowings/{$open->id}")->assertOk()->assertJsonPath('data._links.return.method', 'POST');
    $this->getJson("/api/v1/borrowings/{$closed->id}")->assertOk()->assertJsonMissingPath('data._links.return');
});
