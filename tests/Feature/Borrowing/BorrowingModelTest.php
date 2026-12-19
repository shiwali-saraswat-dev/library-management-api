<?php

declare(strict_types=1);

use App\Models\Borrowing;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => configureLibrary());

it('derives the status from the dates and never stores it', function (): void {
    $active = new Borrowing(['due_at' => CarbonImmutable::now()->addDays(3), 'returned_at' => null]);
    $overdue = new Borrowing(['due_at' => CarbonImmutable::now()->subDay(), 'returned_at' => null]);
    $returned = new Borrowing(['due_at' => CarbonImmutable::now()->subDay(), 'returned_at' => CarbonImmutable::now()]);

    expect($active->status)->toBe('active')
        ->and($overdue->status)->toBe('overdue')
        ->and($returned->status)->toBe('returned');
});

it('open() returns only loans that have not been returned', function (): void {
    $open = Borrowing::factory()->create();
    Borrowing::factory()->returned()->create();

    expect(Borrowing::query()->open()->pluck('id')->all())->toBe([$open->id]);
});

it('overdue() returns only open loans past their due date', function (): void {
    $late = Borrowing::factory()->overdue(2)->create();
    Borrowing::factory()->create();                         // not due yet
    Borrowing::factory()->overdue(2)->returned()->create(); // closed

    expect(Borrowing::query()->overdue()->pluck('id')->all())->toBe([$late->id]);
});

it('hides the is_open helper column from serialisation', function (): void {
    expect(Borrowing::factory()->create()->toArray())->not->toHaveKey('is_open');
});

it('database refuses a second open loan of the same book to the same member', function (): void {
    $first = Borrowing::factory()->create();

    expect(fn () => Borrowing::factory()->create([
        'book_id' => $first->book_id,
        'member_id' => $first->member_id,
    ]))->toThrow(UniqueConstraintViolationException::class);
})->skip(
    fn (): bool => DB::connection()->getDriverName() !== 'mysql',
    'The partial unique index backing this rule is MySQL-specific.'
);
