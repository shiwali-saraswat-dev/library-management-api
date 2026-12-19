<?php

declare(strict_types=1);

use App\Models\Borrowing;

beforeEach(fn () => configureLibrary());

it('rejects unauthenticated requests on every borrowing endpoint', function (string $method, string $uri): void {
    $this->json($method, $uri)
        ->assertUnauthorized()
        ->assertJsonStructure(ERROR_ENVELOPE)
        ->assertJsonPath('error_code', 'UNAUTHENTICATED');
})->with([
    'list' => ['GET', '/api/v1/borrowings'],
    'checkout' => ['POST', '/api/v1/borrowings'],
    'show' => ['GET', '/api/v1/borrowings/1'],
    'return' => ['POST', '/api/v1/borrowings/1/return'],
]);

/**
 * Role matrix. Roles -> permissions come from RolePermissionSeeder:
 * everyone can list, only staff can check out and return.
 * ADJUST the dataset if your seeder grants differently.
 */
it('applies the role matrix to list, checkout and return', function (
    string $role,
    bool $canCheckout,
    bool $canReturn,
): void {
    actingAsRole($role);

    $this->getJson('/api/v1/borrowings')->assertOk();

    $book = bookWithCopies(2, 2);
    $borrower = memberUser();

    $this->postJson('/api/v1/borrowings', ['book_id' => $book->id, 'member_id' => $borrower->id], idempotencyHeaders())
        ->assertStatus($canCheckout ? 201 : 403);

    $openLoan = Borrowing::factory()->create(['member_id' => memberUser()->id]);

    $this->postJson("/api/v1/borrowings/{$openLoan->id}/return")
        ->assertStatus($canReturn ? 200 : 403);
})->with([
    'owner' => ['owner', true, true],
    'admin' => ['admin', true, true],
    'librarian' => ['librarian', true, true],
    'member' => ['member', false, false],
]);

it('lets a member view only their own borrowing', function (): void {
    $member = actingAsRole('member');
    $own = Borrowing::factory()->create(['member_id' => $member->id]);
    $others = Borrowing::factory()->create(['member_id' => memberUser()->id]);

    $this->getJson("/api/v1/borrowings/{$own->id}")->assertOk()->assertJsonPath('data.id', $own->id);
    $this->getJson("/api/v1/borrowings/{$others->id}")->assertForbidden()->assertJsonStructure(ERROR_ENVELOPE);
});

it('lets staff view any borrowing', function (string $role): void {
    actingAsRole($role);
    $loan = Borrowing::factory()->create(['member_id' => memberUser()->id]);

    $this->getJson("/api/v1/borrowings/{$loan->id}")->assertOk()->assertJsonPath('data.id', $loan->id);
})->with(['owner', 'admin', 'librarian']);

it('returns 404 in the standard envelope for an unknown borrowing', function (): void {
    actingAsRole('librarian');

    $this->getJson('/api/v1/borrowings/999999')->assertNotFound()->assertJsonStructure(ERROR_ENVELOPE);
});

it('does not route non-numeric ids', function (): void {
    actingAsRole('librarian');

    $this->getJson('/api/v1/borrowings/abc')->assertNotFound();
});
