<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

// Un día por petición: mandar la lista entera borra lo que se puso desde otra pantalla.
class GuardarExcepcionDeHorarioRequest extends FormRequest
{
    private const HORA = 'regex:/^(([01]\d|2[0-3]):[0-5]\d|24:00)$/';

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // De hoy a dos años: una fecha mal tecleada no se queda guardada para siempre.
            'fecha' => ['required', 'date_format:Y-m-d', 'after_or_equal:today',
                'before:'.now()->addYears(2)->toDateString()],
            'cerrado' => ['required', 'boolean'],
            // Las dos horas o ninguna: es lo que exige el CHECK de la tabla.
            'abre' => ['required_if:cerrado,false,0', 'nullable', 'string', self::HORA],
            'cierra' => ['required_if:cerrado,false,0', 'nullable', 'string', self::HORA],
            // Para recordar después por qué se puso.
            'motivo' => ['nullable', 'string', 'max:120'],
        ];
    }

    public function messages(): array
    {
        return [
            'fecha.after_or_equal' => 'Esa fecha ya pasó.',
            'abre.required_if' => 'Si ese día abres, di a qué hora.',
            'cierra.required_if' => 'Si ese día abres, di hasta qué hora.',
        ];
    }

    public function withValidator(Validator $validador): void
    {
        $validador->after(function (Validator $v): void {
            if ($this->boolean('cerrado')) {
                return;
            }

            $abre = (string) $this->input('abre');
            $cierra = (string) $this->input('cierra');

            if ($abre === '' || $cierra === '' || $cierra > $abre) {
                return;
            }

            // No cruza la medianoche: el día siguiente ya tiene su propia fila única.
            $v->errors()->add('cierra', 'En un día suelto la hora de cierre tiene que ser posterior '
                .'a la de apertura. Si esa noche vas a trasnochar, usa el interruptor de recibir pedidos.');
        });
    }
}
