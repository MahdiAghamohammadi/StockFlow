<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RejectsUnknownFields;
use App\Models\StockMovement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StockTransferRequest extends FormRequest
{
    use RejectsUnknownFields;

    public function authorize(): bool
    {
        return $this->user()->can('transfer', StockMovement::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'product_id' => ['bail', 'required', 'integer', 'min:1', 'max:'.PHP_INT_MAX, Rule::exists('products', 'id')],
            'from_warehouse_id' => ['bail', 'required', 'integer', 'min:1', 'max:'.PHP_INT_MAX, Rule::exists('warehouses', 'id')],
            'to_warehouse_id' => ['bail', 'required', 'integer', 'min:1', 'max:'.PHP_INT_MAX, Rule::exists('warehouses', 'id'), 'different:from_warehouse_id'],
            'quantity' => ['required', 'integer:strict', 'min:1', 'max:'.PHP_INT_MAX],
        ];
    }
}
