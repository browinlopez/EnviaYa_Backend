<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Controllers\Admin\Api\AjustesDelAreaController;
use App\Support\CatalogoDeAjustes;
use Illuminate\Foundation\Http\FormRequest;

// Solo las claves del grupo de la ruta: lo demás de Ajustes sigue siendo de Tecnología.
class GuardarAjustesDelAreaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $todas = CatalogoDeAjustes::reglas();
        $claves = AjustesDelAreaController::GRUPOS[(string) $this->route('grupo')] ?? [];

        return array_intersect_key($todas, array_flip($claves));
    }
}
