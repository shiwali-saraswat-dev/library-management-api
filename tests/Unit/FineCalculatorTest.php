<?php

declare(strict_types=1);

use App\Services\FineCalculator;
use Carbon\CarbonImmutable;

/** Pure arithmetic: no app, no database. */
dataset('fine scenarios', [
    'returned before the due date' => ['2026-11-10 23:59:59', '2026-11-08 09:00:00', 0, 0],
    'returned on the due date' => ['2026-11-10 23:59:59', '2026-11-10 23:59:59', 0, 0],
    'one calendar day late' => ['2026-11-10 23:59:59', '2026-11-11 00:00:00', 0, 200],
    'three days late' => ['2026-11-10 23:59:59', '2026-11-13 18:30:00', 0, 600],
    'capped at the maximum' => ['2026-11-10 23:59:59', '2026-11-30 10:00:00', 0, 800],
    'inside the grace period' => ['2026-11-10 23:59:59', '2026-11-12 10:00:00', 2, 0],
    'first day beyond the grace period' => ['2026-11-10 23:59:59', '2026-11-13 10:00:00', 2, 200],
]);

it('calculates the fine in integer minor units', function (string $due, string $asOf, int $grace, int $expected): void {
    $calculator = new FineCalculator(perDayMinor: 200, maxMinor: 800, graceDays: $grace);

    expect($calculator->calculate(CarbonImmutable::parse($due), CarbonImmutable::parse($asOf)))->toBe($expected);
})->with('fine scenarios');

it('is absolute, so running it twice never double-counts', function (): void {
    $calculator = new FineCalculator(200, 50000);
    $due = CarbonImmutable::parse('2026-11-10 23:59:59');
    $asOf = CarbonImmutable::parse('2026-11-14 12:00:00');

    expect($calculator->calculate($due, $asOf))->toBe($calculator->calculate($due, $asOf))->toBe(800);
});

it('counts whole calendar days overdue', function (): void {
    $calculator = new FineCalculator(200, 50000);

    expect($calculator->daysOverdue(
        CarbonImmutable::parse('2026-11-10 23:59:59'),
        CarbonImmutable::parse('2026-11-12 00:00:01'),
    ))->toBe(2);
});
