<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Validation\Validator;

trait RejectsUnknownFields
{
    /** @return array<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $allowedFields = array_unique(array_map(fn (string $field): string => explode('.', $field)[0], array_keys($this->rules())));

            foreach (array_diff(array_keys($this->all()), $allowedFields) as $field) {
                $validator->errors()->add($field, 'This field is not allowed.');
            }
        }];
    }
}
