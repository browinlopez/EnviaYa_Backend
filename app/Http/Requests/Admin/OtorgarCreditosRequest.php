<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** Domicilios gratis que la central regala: pocos a la vez y con motivo para la auditoría. */
class OtorgarCreditosRequest extends FormRequest
{
    public const MOTIVOS = ['compensacion', 'cortesia'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'cantidad' => ['required', 'integer', 'min:1', 'max:10'],
            'dias' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
            'motivo' => ['required', 'in:'.implode(',', self::MOTIVOS)],
        ];
    }
}
