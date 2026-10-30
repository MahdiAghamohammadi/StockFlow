<?php

namespace App\Http\Requests;

use App\Models\Order;
use Illuminate\Validation\Rule;

class OrderIndexRequest extends PaginationRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('viewAny', Order::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return parent::rules() + [
            'status' => ['sometimes', Rule::in(['pending', 'confirmed', 'fulfilled', 'cancelled'])],
            'warehouse_id' => ['sometimes', 'integer', 'min:1', 'max:'.PHP_INT_MAX],
        ];
    }
}
