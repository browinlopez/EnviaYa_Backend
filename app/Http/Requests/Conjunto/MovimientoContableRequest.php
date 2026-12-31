<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexLedgerCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Un gasto o un ingreso. Al corregirlo, el tipo no cambia.
class MovimientoContableRequest extends FormRequest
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
            'category_id' => 'required|integer',
            'happened_on' => ['required', 'date_format:Y-m-d', 'after:2020-01-01', 'before_or_equal:'.now((string) config('app.timezone'))->toDateString()],
            'description' => 'required|string|max:200',
            'supplier' => 'nullable|string|max:120',
            'amount' => 'required|numeric|min:1|max:10000000000',
            'supports' => 'nullable|array|max:3',
            'supports.*' => 'file|mimes:jpg,jpeg,png,webp,heic,heif,pdf|max:5120',
        ];
    }
}
