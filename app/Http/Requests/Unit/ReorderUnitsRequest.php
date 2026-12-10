<?php

namespace App\Http\Requests\Unit;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReorderUnitsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>|string>
     */
    public function rules(): array
    {
        return [
            'unitIds' => ['required', 'array', 'min:1'],
            'unitIds.*' => [
                'required',
                'uuid',
                'distinct',
                Rule::exists('units', 'uuid')->where(fn ($query) => $query->where('user_uuid', $this->user()->uuid)),
            ],
        ];
    }
}
