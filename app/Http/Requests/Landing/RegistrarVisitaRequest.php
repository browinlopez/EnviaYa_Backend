<?php

declare(strict_types=1);

namespace App\Http\Requests\Landing;

use App\Models\Conjunto\RegistroDeVisita;
use Illuminate\Foundation\Http\FormRequest;

class RegistrarVisitaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    // Se limpia antes de validar: la cédula con puntos y la placa con guion son válidas.
    protected function prepareForValidation(): void
    {
        $vehiculo = $this->input('vehiculo') ?: null;

        $this->merge([
            'nombre' => trim((string) preg_replace('/\s+/', ' ', (string) $this->input('nombre'))),
            'documento' => RegistroDeVisita::documento((string) $this->input('documento')),
            'telefono' => (string) preg_replace('/\D/', '', (string) $this->input('telefono')),
            'vehiculo' => $vehiculo,
            'placa' => $vehiculo ? RegistroDeVisita::documento((string) $this->input('placa')) : null,
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'codigo' => 'required|string|max:64',
            'nombre' => 'required|string|min:3|max:120',
            'documento' => 'required|string|min:5|max:20',
            'telefono' => 'required|string|min:7|max:15',
            'vehiculo' => 'nullable|string|in:'.implode(',', RegistroDeVisita::VEHICULOS),
            'placa' => 'nullable|required_with:vehiculo|string|min:5|max:7',
            // Ley 1581: el consentimiento es expreso o no se guarda nada.
            'consentimiento' => 'accepted',
            'politica_version' => 'required|string|max:20',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'nombre.*' => 'Escribe tu nombre completo.',
            'documento.*' => 'Escribe tu número de cédula o documento.',
            'telefono.*' => 'Escribe un teléfono válido.',
            'placa.*' => 'Escribe la placa de tu vehículo.',
            'consentimiento.accepted' => 'Falta la autorización de tratamiento de datos.',
        ];
    }

    /** @return array{name: string, document: string, phone: string, vehicle: ?string, plate: ?string, policy_version: string} */
    public function datos(): array
    {
        return [
            'name' => (string) $this->validated('nombre'), 'document' => (string) $this->validated('documento'),
            'phone' => (string) $this->validated('telefono'), 'vehicle' => $this->validated('vehiculo'),
            'plate' => $this->validated('placa'), 'policy_version' => (string) $this->validated('politica_version'),
        ];
    }
}
