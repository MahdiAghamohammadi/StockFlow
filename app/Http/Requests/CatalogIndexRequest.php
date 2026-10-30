<?php

namespace App\Http\Requests;

class CatalogIndexRequest extends PaginationRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = parent::rules() + ['search' => ['sometimes', 'string', 'max:255']];
        if (! $this->routeIs('api.v1.categories.*')) {
            $rules['is_active'] = ['sometimes', 'boolean'];
        }
        if ($this->routeIs('api.v1.products.*')) {
            $rules['category_id'] = ['sometimes', 'integer', 'min:1'];
        }

        return $rules;
    }
}
