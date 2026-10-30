<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RejectsUnknownFields;
use Illuminate\Foundation\Http\FormRequest;

class OrderTransitionRequest extends FormRequest
{
    use RejectsUnknownFields;

    public function authorize(): bool
    {
        return $this->user()->can($this->route()->getActionMethod(), $this->route('order'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}
