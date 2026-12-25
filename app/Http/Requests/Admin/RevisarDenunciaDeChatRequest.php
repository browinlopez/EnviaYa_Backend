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
            'state' => 'required|integer|in:'.ChatReport::EN_REVISION.','.ChatReport::CERRADO,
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
