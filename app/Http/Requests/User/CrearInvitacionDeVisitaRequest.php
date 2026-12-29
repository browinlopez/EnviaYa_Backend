<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use App\Services\Conjuntos\InvitacionesDeVisita;
use Illuminate\Foundation\Http\FormRequest;

class CrearInvitacionDeVisitaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'unit_id' => 'required|integer|min:1',
            'visit_date' => [
                'required', 'date_format:Y-m-d',
                'after_or_equal:'.now()->toDateString(),
                'before_or_equal:'.now()->addDays(InvitacionesDeVisita::DIAS_POR_DELANTE)->toDateString(),
            ],
            'title' => 'nullable|string|max:60',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'visit_date.after_or_equal' => 'Escoge hoy o un día que no haya pasado.',
            'visit_date.before_or_equal' => 'Puedes invitar hasta con '.InvitacionesDeVisita::DIAS_POR_DELANTE.' días de anticipación.',
        ];
    }
}
