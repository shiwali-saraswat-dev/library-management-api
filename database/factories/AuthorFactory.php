<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class AuthorFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name'    => fake()->name(),
            'country' => fake()->country(),
            'dob'     => fake()->date('Y-m-d', '-20 years'),
        ];
    }
}