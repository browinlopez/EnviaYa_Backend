<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Seguridad\ChatReport;
use Illuminate\Foundation\Http\FormRequest;

// Filtros de la bandeja de denuncias; el estado con lista blanca para no responder vacío por error.
class FiltrarDenunciasDeChatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'state' => 'sometimes|nullable|integer|in:'.implode(',', ChatReport::ESTADOS),
            'pendientes' => 'sometimes|boolean',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:200',
            'search' => 'sometimes|nullable|string|max:100',
            'sort' => 'sometimes|nullable|string',
            'dir' => 'sometimes|nullable|in:asc,desc',
        ];
    }
}
