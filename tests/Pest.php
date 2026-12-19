<?php

declare(strict_types=1);

use App\Models\Book;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
| Every Feature test boots the app, starts from an empty database and gets the
| real roles and permissions seeded, so tests use the same guard as production.
*/

pest()->extend(Tests\TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(fn () => $this->seed(RolePermissionSeeder::class))
    ->in('Feature');

// Run just this module with:  vendor/bin/pest --group=borrowing
pest()->group('borrowing')->in('Feature/Borrowing');

/*
|--------------------------------------------------------------------------
| Shared constants and helpers
|--------------------------------------------------------------------------
*/

const AUTH_SUCCESS = [
    'message',
    'data' => ['token', 'token_type', 'user' => ['id', 'name', 'email', 'role']],
    'meta' => ['request_id'],
];

const ERROR_ENVELOPE = ['message', 'error_code', 'errors', 'meta' => ['request_id']];

function registrationPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Shiwa',
        'email' => 'member@example.com',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
    ], $overrides);
}

function memberWithPassword(string $password = 'secret123'): User
{
    $user = User::factory()->create(['password' => Hash::make($password)]);
    $user->assignRole('member');

    return $user;
}

/** Logs in through the real endpoint so the token is a genuine PersonalAccessToken. */
function bearerTokenFor(User $user, string $password = 'secret123'): string
{
    return test()->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => $password,
    ])->json('data.token');
}

/*
|--------------------------------------------------------------------------
| Borrowing & Fine module helpers
|--------------------------------------------------------------------------
*/

/** @param array<string, mixed> $attributes */
function userWithRole(string $role, array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    $user->assignRole($role);

    return $user;
}

/** An active library member (a user holding the `member` role). */
function memberUser(array $attributes = []): User
{
    return userWithRole('member', ['is_active' => true] + $attributes);
}

/**
 * Authenticates the next requests as a fresh user with the given role.
 * Uses Sanctum::actingAs so tests do not consume the login rate-limit buckets.
 */
function actingAsRole(string $role): User
{
    $user = $role === 'member' ? memberUser() : userWithRole($role);
    Sanctum::actingAs($user, [], 'sanctum');

    return $user;
}

/** A fresh Idempotency-Key per call: every checkout is a new attempt unless a test reuses the key. */
function idempotencyHeaders(?string $key = null): array
{
    return ['Idempotency-Key' => $key ?? (string) Str::uuid()];
}

function bookWithCopies(int $available = 1, ?int $total = null, array $attributes = []): Book
{
    return Book::factory()->create([
        'available_copies' => $available,
        'total_copies' => $total ?? max($available, 1),
    ] + $attributes);
}

/**
 * Pins the clock and the library.* config so due dates and fines are deterministic.
 * Call from beforeEach() BEFORE the first request (FineCalculator reads config when it is resolved).
 */
function configureLibrary(): void
{
    test()->travelTo(CarbonImmutable::parse('2026-11-15 10:00:00'));

    config()->set('library.loan_days', 14);
    config()->set('library.max_active_loans', 3);
    config()->set('library.currency', 'INR');
    config()->set('library.fines.per_day_minor', 200);
    config()->set('library.fines.max_minor', 50000);
    config()->set('library.fines.grace_days', 0);
}
