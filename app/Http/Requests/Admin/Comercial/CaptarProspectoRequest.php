<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Comercial;

use App\Models\Comercial\Prospect;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Para el campo y el panel; sin autorización de datos (Ley 1581) no se guarda a nadie.
class CaptarProspectoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'kind' => ['nullable', Rule::in(Prospect::TIPOS)],
            'source' => ['nullable', Rule::in(Prospect::FUENTES)],
            'name' => 'required|string|max:150',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:255',
            'complex_id' => 'nullable|integer|exists:residential_complexes,id',
            'tower_unit' => 'nullable|string|max:60',
            'business_name' => 'nullable|string|max:150',
            'neighborhood' => 'nullable|string|max:120',
            'notes' => 'nullable|string|max:2000',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'assigned_to' => 'nullable|integer',
            'promoter_id' => 'nullable|integer|exists:promoters,id',
            'data_consent' => 'accepted',
        ];
    }

    public function messages(): array
    {
        return ['data_consent.accepted' => 'La persona debe autorizar el uso de sus datos.'];
    }
}
