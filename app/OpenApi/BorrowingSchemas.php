<?php

declare(strict_types=1);

namespace App\OpenApi;

use OpenApi\Annotations as OA;

/**
 * Borrowing schemas. Reuses ApiMeta / ApiError and the Unauthenticated / RateLimited responses
 * from App\OpenApi\Components. Intentionally empty: swagger-php only needs a docblock to attach to.
 *
 * @OA\Schema(
 *     schema="BorrowingInput",
 *     required={"book_id","member_id"},
 *     @OA\Property(property="book_id", type="integer", example=2),
 *     @OA\Property(property="member_id", type="integer", example=4, description="Must be a user with the member role")
 * )
 *
 * @OA\Schema(
 *     schema="Borrowing",
 *     required={"id","status","borrowed_at","due_at","fine"},
 *     @OA\Property(property="id", type="integer", example=42),
 *     @OA\Property(property="status", type="string", enum={"active","overdue","returned"}, description="Derived, never stored"),
 *     @OA\Property(property="borrowed_at", type="string", format="date-time"),
 *     @OA\Property(property="due_at", type="string", format="date-time", description="End of the due day"),
 *     @OA\Property(property="returned_at", type="string", format="date-time", nullable=true),
 *     @OA\Property(property="days_overdue", type="integer", example=0),
 *     @OA\Property(property="fine", type="object",
 *         @OA\Property(property="amount", type="string", example="10.00"),
 *         @OA\Property(property="currency", type="string", example="INR"),
 *         @OA\Property(property="calculated_at", type="string", format="date-time", nullable=true)
 *     ),
 *     @OA\Property(property="book", type="object",
 *         @OA\Property(property="id", type="integer"),
 *         @OA\Property(property="isbn", type="string"),
 *         @OA\Property(property="title", type="string")
 *     ),
 *     @OA\Property(property="member", type="object",
 *         @OA\Property(property="id", type="integer"),
 *         @OA\Property(property="name", type="string"),
 *         @OA\Property(property="email", type="string", format="email")
 *     ),
 *     @OA\Property(property="issued_by", type="object",
 *         @OA\Property(property="id", type="integer"),
 *         @OA\Property(property="name", type="string")
 *     ),
 *     @OA\Property(property="created_at", type="string", format="date-time"),
 *     @OA\Property(property="updated_at", type="string", format="date-time"),
 *     @OA\Property(property="_links", type="object")
 * )
 *
 * @OA\Schema(
 *     schema="BorrowingResponse",
 *     required={"message","data","meta"},
 *     @OA\Property(property="message", type="string", example="Book borrowed successfully."),
 *     @OA\Property(property="data", ref="#/components/schemas/Borrowing"),
 *     @OA\Property(property="meta", ref="#/components/schemas/ApiMeta")
 * )
 *
 * @OA\Schema(
 *     schema="BorrowingListResponse",
 *     required={"message","data","meta"},
 *     @OA\Property(property="message", type="string", example="Success"),
 *     @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Borrowing")),
 *     @OA\Property(property="meta", type="object",
 *         @OA\Property(property="per_page", type="integer", example=15),
 *         @OA\Property(property="next_cursor", type="string", nullable=true),
 *         @OA\Property(property="prev_cursor", type="string", nullable=true),
 *         @OA\Property(property="has_more", type="boolean"),
 *         @OA\Property(property="request_id", type="string")
 *     )
 * )
 */
final class BorrowingSchemas {}
