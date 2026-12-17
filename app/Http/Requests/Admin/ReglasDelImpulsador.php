<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Validation\Rule;

/** Reglas de documento y pago compartidas por el alta y la edición del impulsador. */
final class ReglasDelImpulsador
{
    /** @return array<string, mixed> */
    public static function documentoYPago(?int $ignorar = null): array
    {
        return [
            'document_type' => ['nullable', 'required_with:document_number', Rule::in(['CC', 'CE', 'PPT', 'PAS'])],
            'document_number' => [
                'nullable', 'string', 'regex:/^[A-Za-z0-9]{4,20}$/',
                Rule::unique('promoters', 'document_number')
                    ->where(fn ($q) => $q->where('document_type', request()->input('document_type')))
                    ->ignore($ignorar),
            ],
            'payout_method' => ['nullable', 'required_with:payout_account', Rule::in(['nequi', 'daviplata', 'banco'])],
            'payout_bank' => ['nullable', 'required_if:payout_method,banco', 'string', 'max:60'],
            'payout_account_type' => ['nullable', 'required_if:payout_method,banco', Rule::in(['ahorros', 'corriente'])],
            'payout_account' => ['nullable', 'string', 'regex:/^[0-9]{6,20}$/'],
        ];
    }

    /** @return array<string, string> */
    public static function mensajes(): array
    {
        return [
            'document_number.unique' => 'Ya hay un impulsador con ese documento.',
            'document_number.regex' => 'El documento lleva de 4 a 20 letras o números, sin puntos ni espacios.',
            'payout_account.regex' => 'La cuenta lleva solo números (de 6 a 20), sin puntos ni guiones.',
            'payout_bank.required_if' => 'Indica el banco.',
            'payout_account_type.required_if' => 'Indica si es de ahorros o corriente.',
            'data_consent.accepted' => 'Sin la autorización de tratamiento de datos no se puede registrar.',
        ];
    }
}
