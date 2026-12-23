<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Comercial;

use App\Models\Comercial\ProspectEvent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AnotarEnProspectoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(ProspectEvent::MANUALES)],
            'note' => 'required|string|max:2000',
        ];
    }
}
