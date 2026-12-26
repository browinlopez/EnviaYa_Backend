<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Seguridad\ChatReport;
use Illuminate\Foundation\Http\FormRequest;

// Mover una denuncia: cerrarla exige decir qué se concluyó, porque es la constancia ante la tienda.
class RevisarDenunciaDeChatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Abierta solo se pide para reabrir una revisada; el controlador decide qué hacer.
            'state' => 'required|integer|in:'.implode(',', ChatReport::ESTADOS),
            'review_note' => 'required_if:state,'.ChatReport::CERRADO.'|nullable|string|max:2000',
        ];
    }

    public function messages(): array
    {
        return [
            'review_note.required_if' => 'Para marcarla revisada hay que escribir qué se concluyó.',
        ];
    }
}
