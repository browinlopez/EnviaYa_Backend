<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Business\ConsultaDeNegociosController;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Order\CotizacionController;
use App\Http\Controllers\Order\OrderController;
use App\Http\Requests\Business\VerNegocioRequest;
use App\Http\Requests\Negocio\ComprasDelEmpleadoRequest;
use App\Http\Resources\Pedido\PedidoDelCompradorResource;
use App\Models\Business;
use App\Models\Order\OrdersSales;
use App\Services\CreditoDeTienda;
use App\Services\Equipo\EmpleadoComoCliente;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

// ADR-011: la tienda sale del vínculo de quien pregunta, nunca de `X-Negocio` ni del cuerpo.
class CompraDelEmpleadoController extends Controller
{
    private const POR_PAGINA = 20;

    // Lo que decide el vínculo y no quien pide: se descarta del cuerpo antes de armar el pedido.
    private const FIJADOS = ['user_id', 'busines_id', 'business_id', 'pickup', 'address_id', 'preorder_message_id'];

    public function __construct(private readonly EmpleadoComoCliente $empleados, private readonly CreditoDeTienda $creditos) {}

    public function index(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->user_id;
        $tiendas = $this->empleados->tiendasDe($userId);
        $negocios = Business::whereIn('id', array_keys($tiendas))->where('is_active', true)->orderBy('name')->get();

        return response()->json(['data' => $negocios->map(function (Business $b) use ($tiendas, $userId) {
            $cupo = $this->creditos->cupo((int) $b->id, $userId);

            return [
                'negocio_id' => (int) $b->id,
                'nombre' => $b->name,
                'logo' => $b->logo,
                'tipo' => (int) $b->type,
                'rol' => $tiendas[(int) $b->id],
                'abierta' => (bool) $b->recibiendo_ahora,
                'cupo' => $cupo,
                'debe' => $cupo['usado'],
                'puede_fiar' => $cupo['disponible'] > 0 && $this->creditos->resumenDeLaTienda((int) $b->id)['puede_vender'],
            ];
        })->values()]);
    }

    public function catalogo(Request $request, int $negocio): Response
    {
        if ($no = $this->sinVinculo($request, $negocio)) {
            return $no;
        }

        $ficha = VerNegocioRequest::createFrom($request);
        $ficha->replace(['busines_id' => $negocio, 'user_id' => (int) $request->user()->user_id]);
        $ficha->setContainer(app())->setRedirector(app('redirect'));
        $ficha->validateResolved();

        return app(ConsultaDeNegociosController::class)->show($ficha);
    }

    public function cotizar(Request $request, int $negocio): Response
    {
        if ($no = $this->sinVinculo($request, $negocio)) {
            return $no;
        }

        $this->fijar($request, $negocio);

        return app()->call([app(CotizacionController::class), 'cotizar'], ['request' => $request]);
    }

    public function pedir(Request $request, int $negocio): Response
    {
        if ($no = $this->sinVinculo($request, $negocio)) {
            return $no;
        }

        $this->fijar($request, $negocio);
        $request->attributes->set(EmpleadoComoCliente::COMPRA, true);

        return app()->call([app(OrderController::class), 'store'], ['request' => $request]);
    }

    public function compras(ComprasDelEmpleadoRequest $request, int $negocio): Response
    {
        if ($no = $this->sinVinculo($request, $negocio)) {
            return $no;
        }

        $comprador = DB::table('buyers')->where('user_id', $request->user()->user_id)->value('id');
        $pagina = OrdersSales::where('sales.buyer_id', (int) $comprador)
            ->where('sales.business_id', $negocio)
            ->confirmados()
            ->orderByDesc('sales.id')
            ->with('details.product.category', 'business.municipality', 'promotions', 'payments', 'pagoConSaldo', 'address.municipality.department.country', 'address.department', 'address.alias', 'domiciliary.user')
            ->paginate(self::POR_PAGINA, ['sales.*'], 'pagina', (int) ($request->validated('pagina') ?? 1));
        OrdersSales::precargarResenas($pagina->items());

        return response()->json([
            'data' => collect($pagina->items())->map(fn ($p) => (new PedidoDelCompradorResource($p))->resolve())->values(),
            'pagina' => $pagina->currentPage(),
            'por_pagina' => $pagina->perPage(),
            'total' => $pagina->total(),
        ]);
    }

    // Quien ya no es del equipo no compra aquí; lo que deba lo sigue viendo la tienda.
    private function sinVinculo(Request $request, int $negocio): ?JsonResponse
    {
        $userId = (int) $request->user()->user_id;
        $activa = Business::whereKey($negocio)->where('is_active', true)->exists();

        if (! $activa || ! $this->empleados->esEmpleado($userId, $negocio)) {
            return response()->json([
                'message' => 'Ya no eres parte del equipo de esta tienda, por eso no puedes comprarle desde aquí.',
                'reason' => 'no_es_empleado',
            ], 403);
        }

        $this->empleados->vincular($userId, $negocio);

        return null;
    }

    // Siempre para recoger en su tienda y a su nombre, venga lo que venga en el cuerpo.
    private function fijar(Request $request, int $negocio): void
    {
        $request->query->replace([]);
        $request->replace(Arr::except($request->input(), self::FIJADOS) + [
            'user_id' => (int) $request->user()->user_id,
            'busines_id' => $negocio,
            'pickup' => true,
        ]);
    }
}
