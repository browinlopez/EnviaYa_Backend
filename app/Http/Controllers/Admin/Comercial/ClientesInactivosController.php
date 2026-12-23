<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Comercial;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Comercial\CuponDeRegresoRequest;
use App\Models\Marketing\Coupon;
use App\Queries\ClientesInactivos;
use App\Services\Comercial\RegresoDeClientes;
use App\Support\ListadoPaginado;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClientesInactivosController extends Controller
{
    public function __construct(
        private readonly ClientesInactivos $inactivos,
        private readonly RegresoDeClientes $regreso,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $dias = in_array($request->integer('dias'), ClientesInactivos::DIAS, true) ? $request->integer('dias') : 30;
        $q = DB::query()->fromSub($this->inactivos->consulta($dias), 'i');
        // Siempre por páginas: son datos personales y la lista puede ser larga.
        $request->query->set('page', $request->query('page', '1'));

        return response()->json(ListadoPaginado::responder(
            $request,
            $q,
            ['i.name', 'i.phone'],
            ['ultima_compra' => 'i.ultima_compra', 'pedidos' => 'i.pedidos', 'total' => 'i.total', 'name' => 'i.name'],
            'ultima_compra',
            'desc',
            fn (Builder $f) => ['dias' => $dias, 'total' => $f->reorder()->count(), 'resultados' => $this->inactivos->resultados()],
        ));
    }

    public function cupones(): JsonResponse
    {
        return response()->json($this->regreso->cuponesVigentes()->map(fn (Coupon $c) => [
            'id' => $c->id,
            'code' => $c->code,
            'description' => $c->description,
            'ends_at' => $c->ends_at?->toDateString(),
            'negocio' => $c->business_id ? DB::table('businesses')->where('id', $c->business_id)->value('name') : null,
            'mensaje' => $this->regreso->mensaje($c),
        ])->values());
    }

    public function enviar(CuponDeRegresoRequest $request): JsonResponse
    {
        return response()->json($this->regreso->enviar(
            (int) $request->validated('coupon_id'),
            array_map('intval', (array) $request->validated('user_ids')),
            (int) $request->validated('dias'),
            $request->user(),
        ));
    }
}
