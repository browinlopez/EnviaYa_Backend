<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\GestionarNovedadRequest;
use App\Http\Requests\Admin\NovedadesDeEntregaRequest;
use App\Services\EvidenciaDeEntrega;
use App\Services\NovedadesDeEntrega;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

// Lo que pasó en la calle y cómo se probó la entrega: sirve para resolver reclamos y disputas.
class NovedadesYEvidenciaController extends Controller
{
    private const TOPE = 500;

    public function index(NovedadesDeEntregaRequest $request): JsonResponse
    {
        $f = $request->validated();

        $filas = DB::table('delivery_issues as i')
            ->join('sales as s', 's.id', '=', 'i.sale_id')
            ->leftJoin('businesses as b', 'b.id', '=', 's.business_id')
            ->leftJoin('couriers as c', 'c.id', '=', 'i.courier_id')
            ->leftJoin('users as cu', 'cu.id', '=', 'c.user_id')
            ->leftJoin('buyers as by', 'by.id', '=', 's.buyer_id')
            ->leftJoin('users as bu', 'bu.id', '=', 'by.user_id')
            ->leftJoin('users as rv', 'rv.id', '=', 'i.received_by')
            ->leftJoin('users as hv', 'hv.id', '=', 'i.handled_by')
            ->when(($f['gestion'] ?? null) === 'pendientes', fn ($q) => $q->whereNull('i.handled_at'))
            ->when(($f['gestion'] ?? null) === 'gestionadas', fn ($q) => $q->whereNotNull('i.handled_at'))
            ->when($f['desde'] ?? null, fn ($q, $d) => $q->where('i.created_at', '>=', $d))
            ->when($f['hasta'] ?? null, fn ($q, $h) => $q->where('i.created_at', '<', now()->parse($h)->addDay()))
            ->when($f['motivo'] ?? null, fn ($q, $m) => $q->where('i.reason', $m))
            ->when(($f['estado'] ?? null) === 'devolviendo', fn ($q) => $q->whereNull('i.return_received_at'))
            ->when(($f['estado'] ?? null) === 'recibida', fn ($q) => $q->whereNotNull('i.return_received_at'))
            ->orderByDesc('i.created_at')
            ->limit(self::TOPE)
            ->get([
                'i.id', 'i.sale_id as order_id', 'i.reason', 'i.note', 'i.latitude', 'i.longitude',
                'i.recognized_delivery_fee', 'i.return_received_at', 'i.created_at',
                'b.name as business_name', 'cu.name as courier_name', 'bu.name as buyer_name',
                'rv.name as received_by_name',
                'i.handled_at', 'i.handled_note', 'hv.name as handled_by_name',
            ])
            ->map(function ($n) {
                $n->reason_label = NovedadesDeEntrega::MOTIVOS[$n->reason] ?? $n->reason;
                $n->recognized_delivery_fee = (float) $n->recognized_delivery_fee;

                return $n;
            });

        return response()->json([
            'data' => $filas,
            'truncado' => $filas->count() >= self::TOPE,
            'motivos' => NovedadesDeEntrega::MOTIVOS,
        ]);
    }

    // Gestionarla no toca el pedido ni la devolución: solo deja dicho que la central ya la atendió.
    public function gestionar(GestionarNovedadRequest $request, int $id): JsonResponse
    {
        $cambiadas = DB::table('delivery_issues')->where('id', $id)->whereNull('handled_at')->update([
            'handled_at' => now(),
            'handled_by' => (int) $request->user()->getKey(),
            'handled_note' => (string) $request->validated('nota'),
            'updated_at' => now(),
        ]);

        if ($cambiadas === 0) {
            abort_if(! DB::table('delivery_issues')->where('id', $id)->exists(), 404, 'La novedad no existe.');
            abort(409, 'Esta novedad ya estaba gestionada.');
        }

        return response()->json(['message' => 'Novedad gestionada.']);
    }

    // La foto se firma al pedirla y caduca: es la puerta de la casa de alguien.
    public function evidencia(int $id, EvidenciaDeEntrega $evidencias): JsonResponse
    {
        abort_if(! DB::table('sales')->where('id', $id)->exists(), 404, 'El pedido no existe.');

        $pruebas = DB::table('delivery_proofs as p')
            ->join('delivery_events as e', 'e.id', '=', 'p.delivery_event_id')
            ->join('delivery_assignments as a', 'a.id', '=', 'e.delivery_assignment_id')
            ->leftJoin('users as v', 'v.id', '=', 'p.verified_by')
            ->where('a.sale_id', $id)
            ->orderBy('p.id')
            ->get(['p.proof_type', 'p.created_at', 'v.name as verified_by_name']);

        $novedad = DB::table('delivery_issues as i')
            ->leftJoin('users as rv', 'rv.id', '=', 'i.received_by')
            ->where('i.sale_id', $id)->orderByDesc('i.id')
            ->first(['i.reason', 'i.note', 'i.created_at', 'i.latitude', 'i.longitude',
                'i.return_received_at', 'rv.name as received_by_name']);
        if ($novedad) {
            $novedad->reason_label = NovedadesDeEntrega::MOTIVOS[$novedad->reason] ?? $novedad->reason;
        }

        return response()->json([
            'foto' => $evidencias->de($id),
            'pruebas' => $pruebas,
            'novedad' => $novedad,
        ]);
    }
}
