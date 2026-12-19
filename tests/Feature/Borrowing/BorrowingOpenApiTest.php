<?php

declare(strict_types=1);

use App\Http\Requests\Api\V1\Borrowing\ListBorrowingRequest;
use App\Models\Borrowing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

/**
 * Contract test: fails when the Borrowings OpenAPI annotations drift from the real implementation
 * (routes, auth, query parameters, response shapes, error envelope).
 */
const BORROWING_BASE = '/api/v1';

/** @return array<string, mixed> */
function generatedSpec(): array
{
    static $spec = null;

    if ($spec === null) {
        expect(Artisan::call('l5-swagger:generate'))->toBe(0);

        $file = rtrim((string) config('l5-swagger.defaults.paths.docs'), '/\\')
            .DIRECTORY_SEPARATOR
            .config('l5-swagger.documentations.default.paths.docs_json', 'api-docs.json');

        expect($file)->toBeFile();

        $spec = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    }

    return $spec;
}

/** @return array<string, array<string, mixed>> documented Borrowings operations keyed by "METHOD /path" */
function documentedBorrowingOperations(): array
{
    $operations = [];

    foreach (generatedSpec()['paths'] as $path => $methods) {
        if (! str_starts_with($path, '/borrowings')) {
            continue;
        }

        foreach ($methods as $method => $operation) {
            $operations[strtoupper($method).' '.$path] = $operation;
        }
    }

    return $operations;
}

/** @return array<string, Illuminate\Routing\Route> real Borrowings routes keyed by "METHOD /path" */
function realBorrowingRoutes(): array
{
    $routes = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/borrowings')) {
            continue;
        }

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $routes[$method.' '.substr('/'.$route->uri(), strlen(BORROWING_BASE))] = $route;
        }
    }

    return $routes;
}

/** @return list<string> response codes as strings (PHP turns "401" array keys into ints) */
function responseCodes(array $operation): array
{
    return array_map('strval', array_keys($operation['responses']));
}

beforeEach(fn () => configureLibrary());

it('generates a valid spec that contains the Borrowings tag and every shared schema', function (): void {
    $spec = generatedSpec();

    expect($spec['components']['schemas'])->toHaveKeys(['Borrowing', 'BorrowingInput', 'BorrowingResponse', 'BorrowingListResponse', 'ApiError', 'ApiMeta'])
        ->and($spec['components']['responses'])->toHaveKeys(['Unauthenticated', 'RateLimited'])
        ->and(documentedBorrowingOperations())->not->toBeEmpty();
});

it('documents every real borrowings route, and only real ones', function (): void {
    $documented = array_keys(documentedBorrowingOperations());
    $real = array_keys(realBorrowingRoutes());

    expect(array_values(array_diff($real, $documented)))->toBe([], 'Routes missing from the OpenAPI spec')
        ->and(array_values(array_diff($documented, $real)))->toBe([], 'Documented operations with no matching route');
});

it('marks exactly the authenticated routes as secured', function (): void {
    $routes = realBorrowingRoutes();

    foreach (documentedBorrowingOperations() as $key => $operation) {
        $requiresAuth = in_array('auth:sanctum', $routes[$key]->gatherMiddleware(), true);

        expect(isset($operation['security']))->toBe($requiresAuth, "security mismatch on {$key}");
    }
});

it('uses unique operationIds and the Borrowings tag', function (): void {
    $operations = documentedBorrowingOperations();
    $ids = array_column($operations, 'operationId');

    expect($ids)->toHaveCount(count(array_unique($ids)));

    foreach ($operations as $key => $operation) {
        expect($operation['tags'])->toBe(['Borrowings'], "tag on {$key}");
    }
});

it('documents the standard error responses on every operation', function (): void {
    foreach (documentedBorrowingOperations() as $key => $operation) {
        $codes = responseCodes($operation);

        foreach (['401', '429'] as $code) {
            expect(in_array($code, $codes, true))->toBeTrue("{$key} is missing a {$code} response");
        }
    }

    $ops = documentedBorrowingOperations();
    expect(responseCodes($ops['POST /borrowings']))->toContain('201', '403', '409', '422')
        ->and(responseCodes($ops['POST /borrowings/{borrowing}/return']))->toContain('200', '403', '404', '409');
});

it('requires the Idempotency-Key header on checkout, and the route enforces the idempotency middleware', function (): void {
    $operation = documentedBorrowingOperations()['POST /borrowings'];
    $header = collect($operation['parameters'])->firstWhere('name', 'Idempotency-Key');

    expect($header)->not->toBeNull()
        ->and($header['in'])->toBe('header')
        ->and($header['required'])->toBeTrue()
        ->and(realBorrowingRoutes()['POST /borrowings']->gatherMiddleware())->toContain('idempotency');
});

it('documents exactly the query parameters ListBorrowingRequest accepts', function (): void {
    $documented = collect(documentedBorrowingOperations()['GET /borrowings']['parameters'])
        ->where('in', 'query')->pluck('name')->sort()->values()->all();

    $accepted = collect(array_keys((new ListBorrowingRequest)->rules()))->sort()->values()->all();

    expect($documented)->toBe($accepted);
});

it('accepts every documented enum value and rejects an undocumented one', function (): void {
    actingAsRole('librarian');

    $params = collect(documentedBorrowingOperations()['GET /borrowings']['parameters'])->keyBy('name');

    foreach (['status', 'sort_by', 'sort_dir'] as $name) {
        foreach ($params[$name]['schema']['enum'] as $value) {
            $this->getJson("/api/v1/borrowings?{$name}={$value}")->assertOk();
        }

        $this->getJson("/api/v1/borrowings?{$name}=__not_documented__")->assertUnprocessable();
    }
});

it('returns exactly the fields the Borrowing schema documents', function (): void {
    $schemas = generatedSpec()['components']['schemas'];
    actingAsRole('librarian');
    $loan = Borrowing::factory()->overdue(1)->create();

    $data = $this->getJson("/api/v1/borrowings/{$loan->id}")->assertOk()->json('data');
    $schema = $schemas['Borrowing'];

    expect(array_keys($data))->toEqualCanonicalizing(array_keys($schema['properties']));

    foreach ($schema['required'] as $field) {
        expect($data)->toHaveKey($field);
    }

    foreach (['fine', 'book', 'member', 'issued_by'] as $nested) {
        expect(array_keys($data[$nested]))->toEqualCanonicalizing(array_keys($schema['properties'][$nested]['properties']), "nested {$nested}");
    }
});

it('returns the response envelope that BorrowingResponse documents', function (): void {
    $schema = generatedSpec()['components']['schemas']['BorrowingResponse'];
    actingAsRole('librarian');
    $response = $this->postJson('/api/v1/borrowings', [
        'book_id' => bookWithCopies()->id,
        'member_id' => memberUser()->id,
    ], idempotencyHeaders())->assertCreated();

    expect(array_keys($response->json()))->toEqualCanonicalizing(array_keys($schema['properties']));
});

it('returns the list meta that BorrowingListResponse documents', function (): void {
    $schema = generatedSpec()['components']['schemas']['BorrowingListResponse'];
    actingAsRole('librarian');
    Borrowing::factory()->create();

    $json = $this->getJson('/api/v1/borrowings')->assertOk()->json();

    expect(array_keys($json))->toEqualCanonicalizing(array_keys($schema['properties']))
        ->and(array_keys($json['meta']))->toEqualCanonicalizing(array_keys($schema['properties']['meta']['properties']));
});

it('returns the ApiError envelope on 403, 409 and 422', function (): void {
    $required = generatedSpec()['components']['schemas']['ApiError']['required'];

    actingAsRole('librarian');
    $book = bookWithCopies(0, 1);
    $member = memberUser();

    $conflict = $this->postJson('/api/v1/borrowings', ['book_id' => $book->id, 'member_id' => $member->id], idempotencyHeaders())->assertConflict();
    $invalid = $this->postJson('/api/v1/borrowings', [], idempotencyHeaders())->assertUnprocessable();

    actingAsRole('member');
    $forbidden = $this->postJson('/api/v1/borrowings', [], idempotencyHeaders())->assertForbidden();

    foreach ([$conflict, $invalid, $forbidden] as $response) {
        expect(array_keys($response->json()))->toEqualCanonicalizing($required);
    }
});