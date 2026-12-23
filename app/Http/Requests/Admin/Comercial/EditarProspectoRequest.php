<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Comercial;

use App\Models\Comercial\Prospect;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class EditarProspectoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'stage' => ['sometimes', 'required', Rule::in(Prospect::ETAPAS)],
            'assigned_to' => 'sometimes|nullable|integer',
            'name' => 'sometimes|required|string|max:150',
            'email' => 'sometimes|nullable|email|max:255',
            'notes' => 'sometimes|nullable|string|max:2000',
            'complex_id' => 'sometimes|nullable|integer|exists:residential_complexes,id',
            'tower_unit' => 'sometimes|nullable|string|max:60',
            'business_name' => 'sometimes|nullable|string|max:150',
            'neighborhood' => 'sometimes|nullable|string|max:120',
            'next_contact_at' => 'sometimes|nullable|date_format:Y-m-d|after_or_equal:'.Carbon::now('America/Bogota')->toDateString(),
            'next_contact_note' => 'sometimes|nullable|string|max:200',
        ];
    }
}
