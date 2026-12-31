<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexLedgerCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Una categoría nueva, o el nombre y el estado de una que ya está.
class CategoriaContableRequest extends FormRequest
{
    // El permiso lo pone la ruta.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'kind' => [Rule::requiredIf($this->isMethod('post')), Rule::in(ComplexLedgerCategory::TIPOS)],
            'name' => 'required|string|max:60',
            'is_active' => [Rule::requiredIf($this->isMethod('put')), 'boolean'],
        ];
    }
}
