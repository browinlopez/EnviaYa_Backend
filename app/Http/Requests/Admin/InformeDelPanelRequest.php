<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Reportes\InformeDelPanel;
use Illuminate\Foundation\Http\FormRequest;

// Qué informe y en qué formato; la ventana y los filtros los lee el generador como en la pantalla.
class InformeDelPanelRequest extends FormRequest
{
    // El permiso lo pone el middleware `modulo:reportes` de la ruta.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'formato' => 'required|in:pdf,xlsx',
            'seccion' => 'sometimes|in:todo,'.implode(',', array_keys(InformeDelPanel::SECCIONES)),
            'from' => 'sometimes|nullable|date',
            'to' => 'sometimes|nullable|date',
            'range' => 'sometimes|integer|min:1|max:366',
            'business_id' => 'sometimes|nullable|integer',
            'municipality_id' => 'sometimes|nullable|integer',
            'business_category' => 'sometimes|nullable|integer',
            'complex_id' => 'sometimes|nullable|integer',
            // Solo al enviar por correo: a quién (hasta cinco) y una nota opcional.
            'para' => $this->isMethod('post') ? 'required|array|min:1|max:5' : 'prohibited',
            'para.*' => 'email:rfc|max:150',
            'nota' => 'sometimes|nullable|string|max:500',
        ];
    }

    /** @return list<string> */
    public function secciones(): array
    {
        $s = (string) $this->validated('seccion', 'todo');

        return $s === 'todo' ? array_keys(InformeDelPanel::SECCIONES) : [$s];
    }
}
