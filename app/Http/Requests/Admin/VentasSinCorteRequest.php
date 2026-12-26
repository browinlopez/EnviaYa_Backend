<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// Hasta qué día se buscan ventas sin corte; vacío es hasta ayer.
class VentasSinCorteRequest extends FormRequest
{
    // El permiso lo pone el middleware de la ruta.
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['hasta' => ['nullable', 'date_format:Y-m-d']];
    }
}
