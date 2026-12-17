<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// Filtros del listado de promociones de todas las tiendas.
class PromocionesDelPanelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'business_id' => 'nullable|integer',
            'estado' => 'nullable|in:borrador,enviada,retirada',
        ];
    }
}
