<?php

declare(strict_types=1);

use App\Jobs\RecalculateFinesJob;
use App\Models\Borrowing;
use App\Repositories\BorrowingRepository;
use App\Services\FineCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 02:00:00'));
    config()->set('library.fines.per_day_minor', 200);
    config()->set('library.fines.max_minor', 50000);
});

it('queues a job only for open, overdue loans', function (): void {
    Queue::fake();

    $overdue = Borrowing::factory()->overdue(3)->create();
    Borrowing::factory()->create();                           // not due yet
    Borrowing::factory()->overdue(3)->returned()->create();   // already closed

    $this->artisan('library:calculate-fines')->assertSuccessful();

    Queue::assertPushed(RecalculateFinesJob::class, 1);
    Queue::assertPushed(RecalculateFinesJob::class, fn (RecalculateFinesJob $job): bool => $job->borrowingIds === [$overdue->id]);
});

it('splits work into chunks', function (): void {
    Queue::fake();
    Borrowing::factory()->overdue(2)->count(5)->create();

    $this->artisan('library:calculate-fines --chunk=2')->assertSuccessful();

    Queue::assertPushed(RecalculateFinesJob::class, 3);   // 2 + 2 + 1
});

it('updates fines and is idempotent when run twice', function (): void {
    $loan = Borrowing::factory()->overdue(4)->create();

    $this->artisan('library:calculate-fines --sync')->assertSuccessful();
    expect($loan->refresh()->fine_minor)->toBe(800)
        ->and($loan->fine_calculated_at)->not->toBeNull();

    $this->artisan('library:calculate-fines --sync')->assertSuccessful();
    expect($loan->refresh()->fine_minor)->toBe(800);
});

it('caps the fine at the configured maximum', function (): void {
    config()->set('library.fines.max_minor', 500);
    $loan = Borrowing::factory()->overdue(30)->create();

    $this->artisan('library:calculate-fines --sync')->assertSuccessful();

    expect($loan->refresh()->fine_minor)->toBe(500);
});

it('never overwrites the final fine of a loan returned in the meantime', function (): void {
    $loan = Borrowing::factory()->overdue(4)->returned()->create(['fine_minor' => 1234]);
    $repository = app(BorrowingRepository::class);

    // The job skips closed loans when it selects them...
    (new RecalculateFinesJob([$loan->id], CarbonImmutable::now()->toIso8601String()))
        ->handle($repository, app(FineCalculator::class));

    // ...and even if a loan is returned AFTER it was selected, the conditional UPDATE is a no-op.
    expect($repository->updateFineIfOpen($loan->id, 999, CarbonImmutable::now()))->toBeFalse()
        ->and($loan->refresh()->fine_minor)->toBe(1234);
});
