<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RejectsUnknownFields;
use App\Models\StockMovement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StockAdjustmentRequest extends FormRequest
{
    use RejectsUnknownFields;

    public function authorize(): bool
    {
        return $this->user()->can($this->routeIs('api.v1.inventory.stock-in') ? 'stockIn' : 'stockOut', StockMovement::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'product_id' => ['bail', 'required', 'integer', 'min:1', 'max:'.PHP_INT_MAX, Rule::exists('products', 'id')],
            'warehouse_id' => ['bail', 'required', 'integer', 'min:1', 'max:'.PHP_INT_MAX, Rule::exists('warehouses', 'id')],
            'quantity' => ['required', 'integer:strict', 'min:1', 'max:'.PHP_INT_MAX],
        ];
    }
}
