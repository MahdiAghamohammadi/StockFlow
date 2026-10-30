<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Order> */
class OrderFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['created_by' => User::factory(), 'warehouse_id' => Warehouse::factory(), 'status' => 'pending', 'total_amount' => '0.00'];
    }
}
