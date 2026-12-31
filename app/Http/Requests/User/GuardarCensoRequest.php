<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use App\Models\Conjunto\ComplexCensus;
use App\Models\Conjunto\ComplexPet;
use App\Models\Conjunto\ComplexVehicle;
use App\Services\Conjuntos\CensoDelConjunto;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// El apartamento no se pide: sale de la residencia.
class GuardarCensoRequest extends FormRequest
{
    // El permiso lo pone la ruta (vive.aqui).
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $vehiculos = $this->input('vehicles');
        if (is_array($vehiculos)) {
            $this->merge(['vehicles' => array_map(
                fn ($v) => is_array($v) && is_string($v['plate'] ?? null) ? ['plate' => CensoDelConjunto::placa($v['plate'])] + $v : $v, $vehiculos,
            )]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'tenure' => ['required', Rule::in([ComplexCensus::PROPIETARIO, ComplexCensus::ARRENDATARIO])],
            // Aquí van juntos carros y motos; el tope de cada uno lo mira el servicio.
            'vehicles' => 'present|array|max:'.(2 * CensoDelConjunto::TOPE),
            'vehicles.*.type' => ['required', Rule::in(ComplexVehicle::TIPOS)],
            'vehicles.*.plate' => 'required|string|min:4|max:10|distinct',
            'vehicles.*.description' => 'nullable|string|max:60',
            'pets' => 'present|array|max:'.CensoDelConjunto::TOPE,
            'pets.*.type' => ['required', Rule::in(ComplexPet::TIPOS)],
            'pets.*.name' => 'required|string|max:40',
            'pets.*.breed' => 'nullable|string|max:40',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'tenure.required' => 'Dinos si eres propietario o arrendatario.',
            'vehicles.*.plate.*' => 'Revisa la placa: entre 4 y 10 letras y números, sin repetirla.',
            'pets.*.name.required' => 'Escribe el nombre de la mascota.',
        ];
    }
}
