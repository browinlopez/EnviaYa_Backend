<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Exceptions\DevolucionNoPermitida;
use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\CambioPorDanadoRequest;
use App\Http\Requests\Negocio\DevolucionesDeLaTiendaRequest;
use App\Http\Requests\Negocio\DevolucionTransferidaRequest;
use App\Http\Requests\Negocio\DevolverVentaRequest;
use App\Models\Order\OrdersSales;
use App\Queries\DevolucionesDeLaTienda;
use App\Services\Devoluciones\CambioPorDanado;
use App\Services\Devoluciones\DevolucionDelMostrador;
use App\Services\Devoluciones\DevolucionDeUnPedido;
use App\Services\Devoluciones\TransferenciaDeLaTienda;
use App\Services\Inventario\SinExistencias;
use App\Services\Negocios\AdministradorDeLaTienda;
use App\Services\Negocios\BitacoraDelNegocio;
use App\Services\NovedadesDeEntrega;
use App\Support\ErrorParaElCliente;
use App\Support\PaginaOpcional;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

// Devolver o cambiar lo ya pagado del Mostrador o de un pedido; la cuenta va en los servicios.
class DevolucionesController extends Controller
{
    public function __construct(
        private readonly DevolucionDelMostrador $mostrador,
        private readonly DevolucionDeUnPedido $pedidos,
        private readonly CambioPorDanado $cambios,
    ) {}

    public function devolvibleDelMostrador(Request $request, int $id): JsonResponse
    {
        return $this->intentar(fn () => response()->json(['data' => $this->mostrador->devolvible($this->venta($request, $id, true))]));
    }

    public function devolverDelMostrador(DevolverVentaRequest $request, int $id): JsonResponse
    {
        $venta = $this->venta($request, $id, true);
        $d = $request->validated();

        return $this->intentar(fn () => $this->hecho($request, 'Devolución registrada.', $this->mostrador->devolver(
            $venta, $this->lineas($d['lineas']), $d['motivo'], $d['nota'] ?? null, $d['destino'] ?? null, $this->quien($request),
        )));
    }

    public function devolvibleDelPedido(Request $request, int $id): JsonResponse
    {
        return $this->intentar(fn () => response()->json(['data' => $this->pedidos->devolvible($this->venta($request, $id, false))]));
    }

    public function devolverDelPedido(DevolverVentaRequest $request, int $id, NovedadesDeEntrega $novedades): JsonResponse
    {
        $pedido = $this->venta($request, $id, false);
        $d = $request->validated();

        if (! isset($d['lineas'])) {
            return $this->recibirElPedidoEntero($pedido, $novedades, $this->quien($request));
        }

        return $this->intentar(fn () => $this->hecho($request, 'Devolución registrada.', $this->pedidos->devolver(
            $pedido, $this->lineas($d['lineas']), $d['motivo'], $d['nota'] ?? null, $d['destino'] ?? null, $this->quien($request),
        )));
    }

    public function index(DevolucionesDeLaTiendaRequest $request, DevolucionesDeLaTienda $lista): JsonResponse
    {
        $d = $request->validated();
        // La forma común de paginar (`per_page`/`page`); `pagina`/`por_pagina` siguen como antes.
        if (PaginaOpcional::pideTanda($request)) {
            [$pagina, $porPagina] = [PaginaOpcional::numero($request), PaginaOpcional::tamano($request)];
            $r = $lista->listar($this->negocio($request), (bool) ($d['pendientes'] ?? false), $pagina, $porPagina);

            return response()->json(['data' => $r['data'], 'meta' => PaginaOpcional::metaDePagina($pagina, $porPagina, $r['total'])]);
        }

        return response()->json($lista->listar($this->negocio($request), (bool) ($d['pendientes'] ?? false),
            (int) ($d['pagina'] ?? 1), (int) ($d['por_pagina'] ?? 50)));
    }

    public function transferida(
        DevolucionTransferidaRequest $request,
        int $id,
        TransferenciaDeLaTienda $transferencia,
        DevolucionesDeLaTienda $lista,
    ): JsonResponse {
        $d = $request->validated();
        $negocio = $this->negocio($request);

        return $this->intentar(function () use ($request, $id, $d, $negocio, $transferencia, $lista) {
            abort_if($transferencia->marcar($negocio, $id, $d['comprobante'] ?? null) === null, 404, 'Esa devolución no es de tu tienda.');
            $ficha = $lista->una($negocio, $id) ?? [];

            if (! AdministradorDeLaTienda::esAdministrador($request)) {
                BitacoraDelNegocio::anotarDelDueno($request, $negocio, array_filter([
                    'devolucion' => $id, 'venta' => $ficha['venta_id'] ?? null, 'monto' => $ficha['monto'] ?? null,
                    'comprobante' => $d['comprobante'] ?? null, 'nota' => $d['nota'] ?? null,
                ], fn ($v) => $v !== null));
            }

            return response()->json(['message' => 'Listo. La devolución quedó transferida.', 'data' => $ficha]);
        });
    }

    public function cambioDelMostrador(CambioPorDanadoRequest $request, int $id): JsonResponse
    {
        return $this->cambiar($request, $this->venta($request, $id, true));
    }

    public function cambioDelPedido(CambioPorDanadoRequest $request, int $id): JsonResponse
    {
        return $this->cambiar($request, $this->venta($request, $id, false));
    }

    private function cambiar(CambioPorDanadoRequest $request, OrdersSales $venta): JsonResponse
    {
        $d = $request->validated();

        return $this->intentar(fn () => $this->hecho($request, 'Cambio registrado.', $this->cambios->cambiar(
            $venta, (int) $d['linea_id'], (float) $d['cantidad'], $d['modo'], $d, $this->quien($request),
        )));
    }

    // La devolución en la puerta de siempre: el pedido «Devolviendo» vuelve entero y se cancela.
    private function recibirElPedidoEntero(OrdersSales $pedido, NovedadesDeEntrega $novedades, int $quien): JsonResponse
    {
        try {
            $novedades->recibirDevolucion($pedido, $quien);
        } catch (RuntimeException $e) {
            return response()->json(['message' => ErrorParaElCliente::mensaje($e)], 422);
        }

        return response()->json(['message' => 'Listo. El pedido quedó cancelado y los productos volvieron al inventario.']);
    }

    /** @param array<string, mixed> $datos */
    private function hecho(Request $request, string $mensaje, array $datos): JsonResponse
    {
        $detalle = array_filter([
            'venta' => $datos['venta_id'] ?? null, 'devolucion' => $datos['devolucion_id'] ?? ($datos['devolucion']['devolucion_id'] ?? null),
            'cambio' => $datos['cambio_id'] ?? null, 'modo' => $datos['modo'] ?? null,
            'monto' => $datos['monto'] ?? ($datos['devolucion']['monto'] ?? null), 'destino' => $datos['destino'] ?? null,
        ], fn ($v) => $v !== null);

        // En una devolución se dice si se rebajó del fiado y a qué cliente, para que la bitácora lo cuente.
        if (isset($datos['devolucion_id'])) {
            $detalle = BitacoraDelNegocio::deLaDevolucion((int) $datos['devolucion_id']) + $detalle;
        }

        // Lo del dueño se deja escrito aquí; lo del administrador lo anota el middleware, con esto sumado.
        if (! AdministradorDeLaTienda::esAdministrador($request)) {
            BitacoraDelNegocio::anotarDelDueno($request, $this->negocio($request), $detalle);
        } elseif (isset($datos['devolucion_id'])) {
            // En la petición original: el FormRequest es una copia y el middleware no la ve.
            request()->attributes->set(BitacoraDelNegocio::ATRIBUTO_DETALLE, $detalle);
        }

        return response()->json(['message' => $mensaje, 'data' => $datos], 201);
    }

    /** @param callable(): JsonResponse $hacer */
    private function intentar(callable $hacer): JsonResponse
    {
        try {
            return $hacer();
        } catch (DevolucionNoPermitida|SinExistencias $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (QueryException $e) {
            // Las guardias de la base: dos devoluciones a la vez o más de lo vendido.
            if ((string) $e->getCode() !== '23514') {
                throw $e;
            }
            report($e);

            return response()->json(['message' => 'No se pudo: alguien ya devolvió parte de esto. Recarga y revisa las cantidades.'], 422);
        }
    }

    private function venta(Request $request, int $id, bool $delMostrador): OrdersSales
    {
        $venta = OrdersSales::whereKey($id)->where('business_id', $this->negocio($request))
            ->when($delMostrador, fn ($q) => $q->where('channel', 'pos'), fn ($q) => $q->whereIn('channel', OrdersSales::CANALES_DE_PEDIDO))
            ->first();

        abort_if($venta === null, 404, $delMostrador ? 'Esa venta no es de tu tienda.' : 'Ese pedido no es de tu tienda.');

        return $venta;
    }

    /**
     * @param  list<array<string, mixed>>  $lineas
     * @return list<array{linea_id: int, cantidad: float, al_estante: float|null}>
     */
    private function lineas(array $lineas): array
    {
        return array_map(fn (array $l) => [
            'linea_id' => (int) $l['linea_id'],
            'cantidad' => (float) $l['cantidad'],
            'al_estante' => isset($l['al_estante']) ? (float) $l['al_estante'] : null,
        ], array_values($lineas));
    }

    private function negocio(Request $request): int
    {
        return (int) $request->attributes->get('busines_id');
    }

    // Quien de verdad lo hizo, aunque el administrador atienda como el dueño.
    private function quien(Request $request): int
    {
        return (int) AdministradorDeLaTienda::quien($request)?->getKey();
    }
}
