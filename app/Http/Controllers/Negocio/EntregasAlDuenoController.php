<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\Equipo\EntregaAlDuenoRequest;
use App\Http\Requests\Negocio\Equipo\ListarEntregasRequest;
use App\Http\Requests\Negocio\Equipo\ResolverEntregaRequest;
use App\Services\Avisos;
use App\Services\Inventario\DuenosDeLaTienda;
use App\Services\Negocios\AdministradorDeLaTienda;
use App\Support\Pesos;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

// El efectivo va del domiciliario al administrador y de él al dueño, que confirma que le llegó.
class EntregasAlDuenoController extends Controller
{
    public function index(ListarEntregasRequest $request): JsonResponse
    {
        $negocioId = (int) $request->attributes->get('busines_id');
        $base = DB::table('business_cash_handovers as h')->where('h.business_id', $negocioId);

        $filas = (clone $base)
            ->leftJoin('users as r', 'r.id', '=', 'h.registered_by')
            ->leftJoin('users as d', 'd.id', '=', 'h.resolved_by')
            ->when($request->validated('estado'), fn ($q, $e) => $q->where('h.status', $e))
            ->orderByDesc('h.created_at')->orderByDesc('h.id')->limit(100)
            ->get(['h.*', 'r.name as registered_by_name', 'd.name as resolved_by_name']);

        return response()->json([
            'data' => $filas->map(fn ($f) => [
                'id' => (int) $f->id,
                'amount' => (float) $f->amount,
                'note' => $f->note,
                'status' => $f->status,
                'registered_by' => $f->registered_by_name,
                'resolved_by' => $f->resolved_by_name,
                'resolution_note' => $f->resolution_note,
                'created_at' => $f->created_at,
                'resolved_at' => $f->resolved_at,
            ])->values(),
            'pendiente' => (float) (clone $base)->where('h.status', 'pendiente')->sum('h.amount'),
            'puede_confirmar' => ! AdministradorDeLaTienda::esAdministrador($request),
        ]);
    }

    public function registrar(EntregaAlDuenoRequest $request): JsonResponse
    {
        // La registra quien entrega; el dueño no se entrega plata a sí mismo.
        if (! AdministradorDeLaTienda::esAdministrador($request)) {
            return response()->json(['message' => 'La entrega la registra el administrador; tú la confirmas.'], 403);
        }

        $negocioId = (int) $request->attributes->get('busines_id');
        $quien = AdministradorDeLaTienda::quien($request);
        $monto = round((float) $request->validated('amount'), 2);

        $id = DB::table('business_cash_handovers')->insertGetId([
            'business_id' => $negocioId,
            'amount' => $monto,
            'note' => $request->validated('note'),
            'registered_by' => $quien?->getKey(),
        ]);

        foreach (DuenosDeLaTienda::de($negocioId) as $dueno) {
            Avisos::para($dueno, 'entrega_de_efectivo', ($quien->name ?? 'Tu administrador')
                .' te entregó '.Pesos::texto($monto).' en efectivo. Confírmalo cuando lo cuentes.', [
                    'business_id' => $negocioId, 'handover_id' => $id,
                ]);
        }

        return response()->json(['message' => 'Entrega registrada. El dueño la confirma al contarla.', 'id' => $id], 201);
    }

    public function resolver(ResolverEntregaRequest $request, int $id): JsonResponse
    {
        $negocioId = (int) $request->attributes->get('busines_id');
        $confirmar = $request->validated('accion') === 'confirmar';

        $cambiadas = DB::table('business_cash_handovers')
            ->where('id', $id)->where('business_id', $negocioId)->where('status', 'pendiente')
            ->update([
                'status' => $confirmar ? 'confirmada' : 'rechazada',
                'resolved_by' => $request->user()->getKey(),
                'resolution_note' => $request->validated('note'),
                'resolved_at' => now(),
            ]);

        if ($cambiadas === 0) {
            $existe = DB::table('business_cash_handovers')->where('id', $id)->where('business_id', $negocioId)->exists();

            return $existe
                ? response()->json(['message' => 'Esa entrega ya estaba resuelta.'], 409)
                : response()->json(['message' => 'Esa entrega no es de esta tienda.'], 404);
        }

        return response()->json(['message' => $confirmar ? 'Entrega confirmada.' : 'Entrega rechazada.']);
    }
}
