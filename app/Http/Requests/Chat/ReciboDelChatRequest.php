<?php

declare(strict_types=1);

namespace App\Http\Requests\Chat;

use Illuminate\Foundation\Http\FormRequest;

// Hasta qué mensaje le llegó o leyó; sin él, hasta el último.
class ReciboDelChatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['hasta' => 'sometimes|nullable|integer|min:1'];
    }
}
