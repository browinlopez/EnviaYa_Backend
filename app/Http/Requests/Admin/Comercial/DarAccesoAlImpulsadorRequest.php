<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Comercial;

use Illuminate\Foundation\Http\FormRequest;

class DarAccesoAlImpulsadorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => 'required|email|max:255|unique:users,email',
            'password' => 'required|string|min:6|max:255',
        ];
    }
}
