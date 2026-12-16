<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Controllers\Admin\Api\DocumentosDomiciliarioApiController as Documentos;
use Illuminate\Foundation\Http\FormRequest;

/** Subir un documento tipado (cédula, licencia, SOAT…) de un domiciliario desde el panel. */
class SubirDocumentoDeDomiciliarioRequest extends FormRequest
{
    // El permiso lo resuelve el middleware de la ruta; repetirlo aquí sería una segunda fuente de verdad.
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => 'required|in:'.implode(',', Documentos::TIPOS),
            'file' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:8192',
            'number' => 'nullable|string|max:60',
            'issued_at' => 'nullable|date|before_or_equal:today',
            // `required_if` y no una regla a mano: Laravel no corre reglas propias sobre un campo que no llegó.
            'expires_at' => 'nullable|required_if:type,'.implode(',', Documentos::CON_VENCIMIENTO).'|date|after:today',
        ];
    }

    public function messages(): array
    {
        return [
            'expires_at.required_if' => 'Ponle la fecha en que se vence.',
            'expires_at.after' => 'Esa fecha ya pasó: así el documento ya está vencido.',
            'issued_at.before_or_equal' => 'La fecha de expedición no puede ser futura.',
            'file.mimes' => 'Sube una foto (JPG, PNG o WEBP) o un PDF.',
            'file.max' => 'El archivo pesa más de 8 MB.',
        ];
    }
}
