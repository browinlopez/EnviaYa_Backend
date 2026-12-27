<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

// Con un solo datáfono no hace falta decir cuál; el medio es QR si no se dice otro.
class CobrarConDatafonoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'datafono_id' => 'sometimes|nullable|integer|min:1',
            'medio' => 'sometimes|nullable|in:qr,tarjeta',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['medio.in' => 'Con el datáfono se cobra con QR o con tarjeta.'];
    }

    public function medio(): string
    {
        return (string) ($this->validated('medio') ?? 'qr');
    }

    public function datafono(): ?int
    {
        $id = $this->validated('datafono_id');

        return $id === null ? null : (int) $id;
    }
}
