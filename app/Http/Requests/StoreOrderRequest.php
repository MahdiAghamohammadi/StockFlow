<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RejectsUnknownFields;
use App\Models\Order;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOrderRequest extends FormRequest
{
    use RejectsUnknownFields;

    public function authorize(): bool
    {
        return $this->user()->can('create', Order::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'warehouse_id' => ['bail', 'required', 'integer', 'min:1', 'max:'.PHP_INT_MAX, Rule::exists('warehouses', 'id')],
            'items' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'items.*' => ['required', 'array:product_id,quantity'],
            'items.*.product_id' => ['bail', 'required', 'integer', 'min:1', 'max:'.PHP_INT_MAX, 'distinct', Rule::exists('products', 'id')],
            'items.*.quantity' => ['required', 'integer:strict', 'min:1', 'max:'.PHP_INT_MAX],
        ];
    }
}
