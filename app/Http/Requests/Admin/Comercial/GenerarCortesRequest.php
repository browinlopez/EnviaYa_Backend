<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Comercial;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

// El periodo se cierra en días de Colombia y no llega a mañana: lo de hoy aún puede crecer.
class GenerarCortesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $hoy = Carbon::now('America/Bogota')->toDateString();

        return [
            'desde' => 'required|date_format:Y-m-d|before_or_equal:hasta',
            'hasta' => "required|date_format:Y-m-d|before_or_equal:{$hoy}",
            'promoter_ids' => 'sometimes|array|max:500',
            'promoter_ids.*' => 'integer',
        ];
    }
}
