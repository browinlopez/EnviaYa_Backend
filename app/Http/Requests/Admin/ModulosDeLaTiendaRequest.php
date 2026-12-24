<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Negocios\ModulosDeLaTienda;
use Illuminate\Foundation\Http\FormRequest;

class ModulosDeLaTiendaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $reglas = ['modulos' => 'required|array', 'motivo' => 'nullable|string|max:300'];
        foreach (array_keys(ModulosDeLaTienda::MODULOS) as $modulo) {
            $reglas["modulos.{$modulo}"] = 'sometimes|boolean';
        }

        return $reglas;
    }
}
