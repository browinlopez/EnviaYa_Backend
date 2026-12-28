<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Negocio\CierresDelNegocioController;
use App\Http\Requests\Admin\ModulosDeLaTiendaRequest;
use App\Http\Requests\Admin\SupervisionDeTiendasRequest;
use App\Models\Product\CatalogUpload;
use App\Queries\Admin\SupervisionDeLasTiendas;
use App\Services\Chat\RespuestasRapidas;
use App\Services\CierreDelDia;
use App\Services\CuadreDeCaja;
use App\Services\Inventario\AjustesDeInventario;
use App\Services\Inventario\KardexDelInventario;
use App\Services\Negocios\CierresDeLaTienda;
use App\Services\Negocios\DocumentosDelCierre;
use App\Services\Negocios\ModulosDeLaTienda;
use App\Services\Negocios\PermisosDelAdministrador;
use App\Support\RangoDeFechas;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

// Inventario y caja de las tiendas vistos desde el panel: consulta, nunca mueve saldo ni plata.
class TiendasApiController extends Controller
{
    public function __construct(private readonly SupervisionDeLasTiendas $tiendas) {}

    public function inventario(): JsonResponse
    {
        return response()->json(['data' => $this->tiendas->inventario()]);
    }

    public function negativos(SupervisionDeTiendasRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->tiendas->negativos($request->integer('business_id') ?: null)]);
    }

    public function traslados(SupervisionDeTiendasRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->tiendas->traslados(
            $request->input('estado'), $request->integer('business_id') ?: null,
        )]);
    }

    public function cajas(SupervisionDeTiendasRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->tiendas->sesionesDeCaja(
            $request->integer('business_id') ?: null, $request->boolean('abiertas'),
        )]);
    }

    public function existencias(SupervisionDeTiendasRequest $request, int $id, KardexDelInventario $kardex): JsonResponse
    {
        $this->existe($id);

        return response()->json($kardex->existencias($id, $request->only(['q', 'filtro', 'pagina', 'por_pagina'])));
    }

    public function movimientos(SupervisionDeTiendasRequest $request, int $id, KardexDelInventario $kardex): JsonResponse
    {
        $this->existe($id);

        return response()->json($kardex->movimientos($id,
            $request->only(['producto', 'tipo', 'desde', 'hasta', 'pagina', 'por_pagina'])));
    }

    // El mismo Cierre que ve la tienda, del día que se pida (hoy si no se dice).
    public function cierre(SupervisionDeTiendasRequest $request, int $id, CierreDelDia $cierre): JsonResponse
    {
        $this->existe($id);
        $dia = Carbon::parse($request->input('fecha') ?? now('America/Bogota')->toDateString(), 'America/Bogota');

        return response()->json(['data' => $cierre->de($id, $dia)]);
    }

    // Los cuadres de caja de la tienda: por defecto los últimos 30 días.
    public function cuadres(SupervisionDeTiendasRequest $request, int $id, CuadreDeCaja $cuadre): JsonResponse
    {
        $this->existe($id);
        $rango = RangoDeFechas::delPanel($request);
        $hasta = $rango[1] ?? now('America/Bogota')->endOfDay();
        $desde = $rango[0] ?? $hasta->copy()->subDays(29)->startOfDay();

        return response()->json(['data' => $cuadre->delPeriodo($id, $desde, $hasta)]);
    }

    // Lo que la tienda configuró en Aliados: avisos y mínimos, respuestas rápidas y cargas de catálogo.
    public function configuracion(int $id, AjustesDeInventario $ajustes, RespuestasRapidas $respuestas): JsonResponse
    {
        $this->existe($id);

        $minimos = DB::table('business_products as bp')
            ->join('products as p', 'p.id', '=', 'bp.product_id')
            ->where('bp.business_id', $id)->whereNotNull('bp.min_stock')
            ->orderBy('p.name')->limit(200)
            ->get(['p.id', 'p.name', 'bp.min_stock', 'bp.display_unit'])
            ->map(fn ($r) => [
                'product_id' => (int) $r->id,
                'name' => $r->name,
                'min_stock' => (float) $r->min_stock,
                'display_unit' => $r->display_unit,
            ]);

        $cargas = CatalogUpload::where('business_id', $id)->orderByDesc('id')->limit(20)->get()
            ->map(fn (CatalogUpload $c) => [
                'id' => (int) $c->catalog_upload_id,
                'nombre_original' => $c->nombre_original,
                'estado' => $c->estado,
                'filas' => (int) $c->filas,
                'creados' => (int) $c->creados,
                'actualizados' => (int) $c->actualizados,
                'rechazados' => (int) $c->rechazados,
                'created_at' => $c->created_at,
            ]);

        return response()->json([
            'inventario' => $ajustes->de($id),
            'minimos' => $minimos,
            'respuestas_rapidas' => $respuestas->de($id)['data'],
            'cargas' => $cargas,
        ]);
    }

    // Los cierres guardados de la tienda, un renglón por día; por defecto los últimos 30.
    public function cierres(SupervisionDeTiendasRequest $request, int $id, CierresDeLaTienda $cierres): JsonResponse
    {
        $this->existe($id);
        [$desde, $hasta] = CierresDelNegocioController::periodo($request);

        return response()->json(['data' => $cierres->historial($id, $desde, $hasta)]);
    }

    public function cierreGuardado(int $id, int $cierre, CierresDeLaTienda $cierres): JsonResponse
    {
        $this->existe($id);
        $detalle = $cierres->detalle($id, $cierre);
        abort_if($detalle === null, 404, 'Ese cierre no existe.');

        return response()->json(['data' => $detalle]);
    }

    public function cierresExcel(SupervisionDeTiendasRequest $request, int $id, DocumentosDelCierre $documentos): BinaryFileResponse
    {
        $this->existe($id);
        [$desde, $hasta] = CierresDelNegocioController::periodo($request);

        return $documentos->excel($id, $desde, $hasta);
    }

    public function cierrePdf(int $id, int $cierre, DocumentosDelCierre $documentos): Response
    {
        $this->existe($id);

        return $documentos->pdf($id, $cierre) ?? abort(404, 'Ese cierre no existe.');
    }

    // Lo que VeciPa'Ya le tiene prendido o apagado a esta tienda, y quiénes la administran.
    public function modulos(int $id): JsonResponse
    {
        $this->existe($id);

        return response()->json([
            'data' => ModulosDeLaTienda::estado($id),
            'equipo' => DB::table('business_memberships as m')->join('roles as r', 'r.id', '=', 'm.role_id')
                ->join('users as u', 'u.id', '=', 'm.user_id')
                ->where('m.business_id', $id)->where('m.is_active', true)->where('r.scope', 'business')
                ->orderBy('r.name')->orderBy('u.name')
                ->get(['u.id', 'u.name', 'u.email', 'r.name as rol', 'm.permissions'])
                // Al dueño no le aplica: lo ve todo. Al administrador, lo que su dueño le dejó.
                ->map(fn ($f) => ['user_id' => (int) $f->id, 'name' => $f->name, 'email' => $f->email,
                    'rol' => $f->rol === 'owner' ? 'dueno' : 'administrador',
                    'permisos' => $f->rol === 'owner' ? null : PermisosDelAdministrador::leer($f->permissions)])->values(),
        ]);
    }

    public function guardarModulos(ModulosDeLaTiendaRequest $request, int $id): JsonResponse
    {
        $this->existe($id);
        ModulosDeLaTienda::guardar($id, $request->validated('modulos'), $request->validated('motivo'), (int) $request->user()->user_id);

        return response()->json(['message' => 'Módulos de la tienda guardados.', 'data' => ModulosDeLaTienda::estado($id)]);
    }

    private function existe(int $id): void
    {
        abort_unless(DB::table('businesses')->where('id', $id)->exists(), 404, 'Negocio no encontrado.');
    }
}
