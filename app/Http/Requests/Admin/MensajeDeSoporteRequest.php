<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// Lo que escribe la central en una conversación ajena: solo texto, sin tarjetas.
class MensajeDeSoporteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'content' => 'required|string|min:2|max:1000',
            'client_key' => 'sometimes|nullable|uuid',
        ];
    }
}
