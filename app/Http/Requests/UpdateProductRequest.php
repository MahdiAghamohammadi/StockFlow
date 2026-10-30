<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RejectsUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProductRequest extends FormRequest
{
    use RejectsUnknownFields;

    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('product'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'sku' => ['missing'],
            'is_active' => ['sometimes', 'boolean'],
            'category_id' => ['sometimes', 'required', 'integer', Rule::exists('categories', 'id')],
            'price' => ['sometimes', 'required', 'string', 'regex:/^[0-9]{1,13}(?:\.[0-9]{1,2})?$/'],
        ];
    }
}
