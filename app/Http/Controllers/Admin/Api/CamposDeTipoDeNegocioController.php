<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CampoDeTipoDeNegocioRequest;
use App\Models\Business\BusinessCategoryField;
use Illuminate\Http\JsonResponse;

/**
 * Definición de los campos a medida de cada tipo de negocio (business_categories).
 * El valor de cada campo en un negocio concreto lo guarda NegociosApiController
 * al editar la ficha.
 */
class CamposDeTipoDeNegocioController extends Controller
{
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
    public function store(CampoDeTipoDeNegocioRequest $request, $id): JsonResponse
    {
        $datos = $request->campo();
        $datos['business_category_id'] = (int) $id;
        // Al final de la lista del tipo.
        $datos['position'] = (int) BusinessCategoryField::where('business_category_id', (int) $id)
            ->max('position') + 1;

        $campo = BusinessCategoryField::create($datos);

        return response()->json($campo, 201);
    }

    /** PUT business-category-fields/{field} */
    public function update(CampoDeTipoDeNegocioRequest $request, $field): JsonResponse
    {
        $campo = BusinessCategoryField::findOrFail((int) $field);
        $campo->update($request->campo());

        return response()->json($campo);
    }

    /** DELETE business-category-fields/{field} */
    public function destroy($field): JsonResponse
    {
        BusinessCategoryField::where('id', (int) $field)->delete();

        return response()->json(['ok' => true]);
    }
}
