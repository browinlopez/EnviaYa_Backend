<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexAssembly;
use App\Services\Conjuntos\AsambleaDelConjunto;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Citar o cambiar una asamblea. El enlace y el lugar dependen de cómo se hace.
class CitarAsambleaRequest extends FormRequest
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
            'title' => 'required|string|max:120',
            'kind' => ['required', Rule::in(ComplexAssembly::TIPOS)],
            'mode' => ['required', Rule::in(ComplexAssembly::MODOS)],
            'second_call' => 'sometimes|boolean',
            'starts_at' => ['required', 'date_format:Y-m-d H:i', 'after:'.now((string) config('app.timezone'))->format('Y-m-d H:i')],
            'place' => 'required_unless:mode,virtual|nullable|string|max:200',
            'link' => 'required_unless:mode,presencial|nullable|url:https|max:500',
            'agenda' => 'required|string|min:5|max:5000',
            'documentos' => 'sometimes|array|max:'.AsambleaDelConjunto::TOPE_DE_DOCUMENTOS,
            'documentos.*' => 'file|mimes:pdf|max:5120',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'starts_at.after' => 'Escoge una fecha y hora que no hayan pasado.', 'place.required_unless' => 'Escribe dónde será.',
            'link.required_unless' => 'Pega el enlace de la reunión.', 'link.url' => 'El enlace debe empezar por https://',
        ];
    }
}
