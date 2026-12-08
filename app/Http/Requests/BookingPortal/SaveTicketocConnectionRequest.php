<?php

namespace App\Http\Requests\BookingPortal;

use Illuminate\Foundation\Http\FormRequest;

class SaveTicketocConnectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'merchant_id' => ['required', 'uuid'],
        ];
    }

    /**
     * @return array{merchant_id: string}
     */
    public function credentials(): array
    {
        return [
            'merchant_id' => strtolower(trim((string) $this->input('merchant_id'))),
        ];
    }
}
