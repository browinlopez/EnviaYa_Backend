<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use App\Models\Conjunto\ComplexPayment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// «Ya pagué»: el apartamento sale de la residencia, no de lo que mande la app.
class ReportarPagoRequest extends FormRequest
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
            'amount' => 'required|numeric|min:1|max:1000000000',
            'paid_on' => ['required', 'date_format:Y-m-d', 'after:2020-01-01', 'before_or_equal:'.now((string) config('app.timezone'))->toDateString()],
            'method' => ['required', Rule::in(ComplexPayment::METODOS)],
            'reference' => 'nullable|string|max:60',
            'note' => 'nullable|string|max:300',
            'proofs' => 'required|array|min:1|max:3',
            'proofs.*' => 'file|mimes:jpg,jpeg,png,webp,heic,heif,pdf|max:5120',
        ];
    }
}
