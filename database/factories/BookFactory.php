<?php

namespace Database\Factories;

use App\Models\Author;
use App\Models\Category;
use App\Models\Book;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Book>
 */
class BookFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $total = fake()->numberBetween(1, 10);

        return [
            'isbn'             => fake()->unique()->isbn13(),
            'title'            => fake()->sentence(3),
            'author_id'        => Author::factory(),
            'category_id'      => Category::factory(),
            'genre'            => fake()->randomElement([
                'Fiction', 'Fantasy', 'Dystopian', 'Adventure',
                'Classic', 'Romance', 'Thriller', 'History',
            ]),
            'total_copies'     => $total,
            'available_copies' => $total,
            'published_at'     => fake()->date(),
        ];
    }

    public function unavailable(): static
    {
        return $this->state(fn () => ['available_copies' => 0]);
    }
}
