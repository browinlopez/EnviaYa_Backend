<?php

declare(strict_types=1);

namespace App\Http\Controllers\Business;

use App\Http\Controllers\Concerns\ComprobarPertenencia;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\ActualizarNegocioRequest;
use App\Http\Requests\Business\CrearNegocioRequest;
use App\Models\Business;
use App\Services\Negocios\DuenosDelNegocio;
use Illuminate\Support\Facades\DB;

class BusinessController extends Controller
{
    use ComprobarPertenencia;

    // Crear negocio con transacción
    public function store(CrearNegocioRequest $request)
    {

        DB::beginTransaction();

        try {
            $business = new Business([
                'name' => $request->name,
                'phone' => $request->phone,
                'address' => $request->address,
                'latitude' => $request->latitude,
                'longitude' => $request->longitude,
                'municipality_id' => $request->municipality_id,
                'NIT' => $request->NIT,
                'razonSocial_DCD' => $request->razonSocial_DCD,
                'logo' => $request->logo,
                'type' => $request->type,
                // Nace apagado: la app de compradores no lo lista hasta que la central lo apruebe.
                'state' => false,
            ]);
            $business->approval_status = Business::PENDIENTE;
            $business->save();

            DB::commit();

            return response()->json([
                'message' => 'Negocio creado: queda en revisión hasta que la central lo apruebe.',
                'en_revision' => true,
                'business' => $business->load('municipality'),
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();

            report($e);

            return response()->json(['message' => 'Error al crear el negocio'], 500);
        }
    }

    // Actualizar negocio
    public function update(ActualizarNegocioRequest $request)
    {

        /*
         * Cambiar el nombre, el NIT o la razon social de OTRA tienda.
         * `busines_id` venia en el cuerpo y no se miraba de quien era.
         */
        if ($no = $this->negarNegocioAjeno($request, $request->busines_id)) {
            return $no;
        }

        DB::beginTransaction();

        try {
            $business = Business::with('owners')->findOrFail($request->busines_id);

            $business->update($request->only([
                'name',
                'phone',
                'address',
                'municipality_id',
                'NIT',
                'razonSocial_DCD',
                'logo',
                'type',
                'state',
            ]));

            if ($request->filled('owner_ids')) {
                app(DuenosDelNegocio::class)->sincronizar((int) $business->getKey(), $request->owner_ids);
            }

            DB::commit();

            $business->load('owners', 'reviews', 'municipality');
            $business->load('products');

            return response()->json([
                'message' => 'Negocio actualizado correctamente',
                'business' => $business,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            report($e);

            return response()->json(['message' => 'Error al actualizar el negocio'], 500);
        }
    }
}
