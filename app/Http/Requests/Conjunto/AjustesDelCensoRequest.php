<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Services\Conjuntos\CensoDelConjunto;
use Illuminate\Foundation\Http\FormRequest;

// Los topes por apartamento que pone cada conjunto; cero es «no se permiten».
class AjustesDelCensoRequest extends FormRequest
{
    // El permiso lo pone la ruta (conjunto:dueno).
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'max_cars' => 'required|integer|min:0|max:'.CensoDelConjunto::TOPE,
            'max_motorcycles' => 'required|integer|min:0|max:'.CensoDelConjunto::TOPE,
            'max_pets' => 'required|integer|min:0|max:'.CensoDelConjunto::TOPE,
        ];
    }
}
