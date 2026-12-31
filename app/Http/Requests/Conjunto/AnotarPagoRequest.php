<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexPayment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Un pago que la administración recibió por fuera de la app.
class AnotarPagoRequest extends FormRequest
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
            'tower' => 'required|string|max:30',
            'apartment' => 'required|string|max:30',
            'amount' => 'required|numeric|min:1|max:1000000000',
            'paid_on' => ['required', 'date_format:Y-m-d', 'after:2020-01-01', 'before_or_equal:'.now((string) config('app.timezone'))->toDateString()],
            'method' => ['required', Rule::in(ComplexPayment::METODOS)],
            'reference' => 'nullable|string|max:60',
            'note' => 'nullable|string|max:300',
        ];
    }
}
