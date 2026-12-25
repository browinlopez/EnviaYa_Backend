<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Negocio\EntregasAlDuenoController;
use App\Http\Requests\Negocio\Inventario\FiltroDeCompras;
use App\Services\Inventario\ComprasDeLaTienda;
use App\Services\Inventario\ConteoDeExistencias;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// Compras, proveedores, conteos y entregas al dueño: la central los lee, no los mueve.
class RegistrosDeLaTiendaApiController extends Controller
{
    public function __construct(
        private readonly ComprasDeLaTienda $compras,
        private readonly ConteoDeExistencias $conteos,
    ) {}

    public function proveedores(int $id): JsonResponse
    {
        $this->existe($id);

        return response()->json(['proveedores' => $this->compras->proveedores($id)]);
    }

    public function compras(FiltroDeCompras $request, int $id): JsonResponse
    {
        $this->existe($id);

        return response()->json(['compras' => $this->compras->compras($id, $request->validated('status'))]);
    }

    public function compra(int $id, int $compra): JsonResponse
    {
        $this->existe($id);

        return $this->siExiste(fn () => ['compra' => $this->compras->compra($id, $compra)]);
    }

    public function conteos(int $id): JsonResponse
    {
        $this->existe($id);

        return response()->json(['conteos' => $this->conteos->lista($id)]);
    }

    public function conteo(int $id, int $conteo): JsonResponse
    {
        $this->existe($id);

        return $this->siExiste(fn () => ['conteo' => $this->conteos->ver($id, $conteo)]);
    }

    // La misma lista que ve el dueño; confirmar o rechazar sigue siendo solo suyo.
    public function entregasAlDueno(Request $request, int $id): JsonResponse
    {
        $this->existe($id);
        $request->attributes->set('busines_id', $id);

        /** @var JsonResponse $respuesta */
        $respuesta = app()->call([app(EntregasAlDuenoController::class), 'index']);
        $datos = $respuesta->getData(true);
        unset($datos['puede_confirmar']);

        return $respuesta->setData($datos);
    }

    /** @param \Closure(): array<string, mixed> $leer */
    private function siExiste(\Closure $leer): JsonResponse
    {
        try {
            return response()->json($leer());
        } catch (RuntimeException $e) {
            // Los servicios avisan «no_existe» cuando el documento es de otra tienda o no está.
            abort_unless($e->getMessage() === 'no_existe', 500, $e->getMessage());

            return response()->json(['message' => 'Esa tienda no tiene ese registro.'], 404);
        }
    }

    private function existe(int $id): void
    {
        abort_unless(DB::table('businesses')->where('id', $id)->exists(), 404, 'Negocio no encontrado.');
    }
}
