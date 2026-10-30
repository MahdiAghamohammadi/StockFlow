<?php

namespace Database\Factories;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Product> */
class ProductFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['name' => fake()->words(3, true), 'category_id' => Category::factory(), 'sku' => strtoupper(fake()->unique()->bothify('SKU-????-####')), 'price' => (string) fake()->numberBetween(0, 99999).'.25', 'is_active' => true];
    }
}
