<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\Business\BusinessCategoryField;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Definición de los campos a medida de cada tipo de negocio (business_categories).
 * El valor de cada campo en un negocio concreto lo guarda NegociosApiController
 * al editar la ficha.
 */
class CamposDeTipoDeNegocioController extends Controller
{
    private const TIPOS = ['text', 'number', 'boolean', 'select'];

    /** GET business-categories/{id}/fields */
    public function index($id): JsonResponse
    {
        return response()->json(
            BusinessCategoryField::where('business_category_id', (int) $id)
                ->orderBy('position')
                ->orderBy('id')
                ->get(['id', 'name', 'data_type', 'options', 'required', 'position'])
        );
    }

    /** POST business-categories/{id}/fields */
    public function store(Request $request, $id): JsonResponse
    {
        $datos = $this->validar($request);
        $datos['business_category_id'] = (int) $id;
        // Al final de la lista del tipo.
        $datos['position'] = (int) BusinessCategoryField::where('business_category_id', (int) $id)
            ->max('position') + 1;

        $campo = BusinessCategoryField::create($datos);

        return response()->json($campo, 201);
    }

    /** PUT business-category-fields/{field} */
    public function update(Request $request, $field): JsonResponse
    {
        $campo = BusinessCategoryField::findOrFail((int) $field);
        $campo->update($this->validar($request));

        return response()->json($campo);
    }

    /** DELETE business-category-fields/{field} */
    public function destroy($field): JsonResponse
    {
        BusinessCategoryField::where('id', (int) $field)->delete();

        return response()->json(['ok' => true]);
    }

    private function validar(Request $request): array
    {
        $datos = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'data_type' => ['required', Rule::in(self::TIPOS)],
            'options' => ['nullable', 'array'],
            'options.*' => ['string', 'max:120'],
            'required' => ['sometimes', 'boolean'],
        ]);

        // Las opciones solo tienen sentido en un desplegable.
        if (($datos['data_type'] ?? null) !== 'select') {
            $datos['options'] = null;
        }
        $datos['required'] = (bool) ($datos['required'] ?? false);

        return $datos;
    }
}
