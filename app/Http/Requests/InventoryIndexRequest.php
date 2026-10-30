<?php

namespace App\Http\Requests;

use App\Models\StockBalance;
use App\Models\StockMovement;
use Illuminate\Validation\Rule;

class InventoryIndexRequest extends PaginationRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('viewAny', $this->routeIs('api.v1.inventory.balances') ? StockBalance::class : StockMovement::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = parent::rules() + [
            'product_id' => ['sometimes', 'integer', 'min:1', 'max:'.PHP_INT_MAX],
            'warehouse_id' => ['sometimes', 'integer', 'min:1', 'max:'.PHP_INT_MAX],
        ];
        if ($this->routeIs('api.v1.inventory.movements')) {
            $rules['type'] = ['sometimes', Rule::in(['in', 'out', 'transfer_in', 'transfer_out'])];
        }

        return $rules;
    }
}
