<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Services\Conjuntos\AlertasDelConjunto;
use Illuminate\Foundation\Http\FormRequest;

// Con cuántos días y a qué hora sale una alerta. Hasta tres recordatorios de lo mismo.
class AlertaDelConjuntoRequest extends FormRequest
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
            'is_on' => 'required|boolean',
            'numbers' => 'required|array|min:1|max:3',
            'numbers.*' => 'integer|distinct|between:1,'.($this->esPorcentaje() ? 100 : 60),
            'sends_at' => 'required|date_format:H:i',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return $this->esPorcentaje()
            ? ['numbers.*.between' => 'El porcentaje va de 1 a 100.', 'numbers.*.distinct' => 'Hay porcentajes repetidos.']
            : ['numbers.*.between' => 'Los días van de 1 a 60.', 'numbers.*.distinct' => 'Hay días repetidos.'];
    }

    private function esPorcentaje(): bool
    {
        return (AlertasDelConjunto::CATALOGO[(string) $this->route('alerta')]['cuando'] ?? null) === AlertasDelConjunto::AL_PORCENTAJE;
    }

    /** @return array{is_on: bool, numbers: list<int>, sends_at: string} */
    public function datos(): array
    {
        return [
            'is_on' => $this->boolean('is_on'),
            'numbers' => array_values(array_map(intval(...), (array) $this->validated('numbers'))),
            'sends_at' => (string) $this->validated('sends_at'),
        ];
    }
}
