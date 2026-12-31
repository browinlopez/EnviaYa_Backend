<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Entre qué horas salen los avisos automáticos y cuándo suena la alarma de vehículos.
class HorarioDeAvisosRequest extends FormRequest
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
            'sends_from' => 'required|date_format:H:i',
            'sends_until' => 'required|date_format:H:i|after:sends_from',
            'vehicle_alert_hours' => 'required|integer|between:1,24',
            'vehicle_alert_from' => 'required|date_format:H:i',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['sends_until.after' => 'La hora final debe ser después de la inicial.'];
    }
}
