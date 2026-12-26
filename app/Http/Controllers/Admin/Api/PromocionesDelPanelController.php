<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PromocionesDelPanelRequest;
use App\Models\Promotion;
use App\Services\PromocionesDeLaTienda;
use App\Support\RangoDeFechas;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

// La central ve las promociones que mandan las tiendas y retira la que no debe circular.
class PromocionesDelPanelController extends Controller
{
    private const ESTADOS = [
        Promotion::BORRADOR => 'borrador',
        Promotion::ENVIADA => 'enviada',
        Promotion::RETIRADA => 'retirada',
    ];

    private const TOPE = 500;

    public function index(PromocionesDelPanelRequest $request): JsonResponse
    {
        $q = DB::table('promotions as p')
            ->join('businesses as b', 'b.id', '=', 'p.business_id')
            ->leftJoin('users as u', 'u.id', '=', 'p.created_by')
            ->select([
                'p.id', 'p.business_id', 'b.name as business_name', 'p.description', 'p.type',
                'p.percentage_discount', 'p.buy_quantity', 'p.pay_quantity', 'p.start_date', 'p.end_date',
                'p.max_uses', 'p.sent_at', 'p.recipients_count', 'p.status', 'p.created_at',
                'u.name as created_by_name',
            ])
            ->selectSub(
                DB::table('sale_discounts as d')->selectRaw('count(*)')->whereColumn('d.promotion_id', 'p.id'),
                'usos',
            )
            ->orderByDesc('p.created_at')
            ->limit(self::TOPE + 1);

        if ($request->filled('business_id')) {
            $q->where('p.business_id', (int) $request->input('business_id'));
        }

        if ($request->filled('estado')) {
            $q->where('p.status', array_search($request->input('estado'), self::ESTADOS, true));
        }

        // Las vigentes algún día del rango; el borrador sin fechas sigue saliendo, como sin filtro.
        RangoDeFechas::cruzar($q, RangoDeFechas::delPanel($request), 'p.start_date', 'p.end_date');

        $filas = $q->get();
        $truncado = $filas->count() > self::TOPE;
        $tipos = array_flip(Promotion::TIPOS_V3);

        $data = $filas->take(self::TOPE)->map(fn ($p) => [
            'id' => (int) $p->id,
            'business_id' => (int) $p->business_id,
            'business_name' => $p->business_name,
            'description' => $p->description,
            'tipo' => $tipos[$p->type] ?? $p->type,
            'porcentaje' => $p->percentage_discount !== null ? (float) $p->percentage_discount : null,
            'lleva' => $p->buy_quantity !== null ? (int) $p->buy_quantity : null,
            'paga' => $p->pay_quantity !== null ? (int) $p->pay_quantity : null,
            'desde' => $p->start_date,
            'hasta' => $p->end_date,
            'max_usos' => $p->max_uses !== null ? (int) $p->max_uses : null,
            'usos' => (int) $p->usos,
            'enviada_at' => $p->sent_at,
            'destinatarios' => (int) $p->recipients_count,
            'estado' => self::ESTADOS[(int) $p->status] ?? (string) $p->status,
            'creada_por' => $p->created_by_name,
            'created_at' => $p->created_at,
        ])->values();

        return response()->json(['data' => $data, 'truncado' => $truncado]);
    }

    // Mismo efecto que cuando la retira el tendero: sale de la campana y deja de rebajar.
    public function retirar(int $id, PromocionesDeLaTienda $promociones): JsonResponse
    {
        $promocion = Promotion::query()->findOrFail($id);

        if ((int) $promocion->state === Promotion::RETIRADA) {
            return response()->json(['message' => 'Esa promoción ya estaba retirada.'], 422);
        }

        $promociones->retirar($promocion);

        return response()->json(['message' => 'Promoción retirada.', 'estado' => 'retirada']);
    }
}
