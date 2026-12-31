<?php

declare(strict_types=1);

namespace App\Http\Controllers\User;

use App\Events\VisitaRespondida;
use App\Http\Controllers\Controller;
use App\Http\Requests\User\ResponderVisitaRequest;
use App\Models\Conjunto\ComplexUnitMembership;
use App\Models\Conjunto\SolicitudDeEntrada;
use App\Services\AutorizacionDelResidente;
use App\Services\Avisos;
use App\Services\AvisosAtendidos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Vale la primera respuesta del apartamento; las siguientes ya no cambian nada.
class VisitasPorAutorizarController extends Controller
{
    public function __construct(private readonly AutorizacionDelResidente $residentes) {}

    /** Las que esperan respuesta, para la pantalla que abre el aviso. */
    public function pendientes(Request $request)
    {
        $userId = (int) $request->user()->user_id;

        // Las visitas a los apartamentos donde tiene residencia abierta (ADR-008 §1).
        $abiertas = DB::table('complex_unit_memberships')
            ->where('user_id', $userId)
            ->whereNull('ended_at')
            ->get(['complex_unit_id', 'confirmation_status']);

        $unidades = $abiertas->where('confirmation_status', ComplexUnitMembership::CONFIRMADA)->pluck('complex_unit_id');
        $residencia = $this->residencia($abiertas->pluck('confirmation_status')->all());

        if ($unidades->isEmpty()) {
            return response()->json(['data' => [], 'residencia' => $residencia]);
        }

        $solicitudes = SolicitudDeEntrada::query()
            ->with('unit.tower')
            ->where('status', SolicitudDeEntrada::estadoV3(SolicitudDeEntrada::PENDIENTE))
            ->where('expires_at', '>', now())
            ->whereIn('complex_unit_id', $unidades)
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        $nombres = DB::table('residential_complexes')
            ->whereIn('id', $solicitudes->pluck('complex_id'))
            ->pluck('name', 'id');

        return response()->json([
            'data' => $solicitudes->map(fn (SolicitudDeEntrada $s) => [
                'id' => $s->id,
                'visitor_name' => $s->visitor_name,
                'kind' => $s->kind,
                'tower' => $s->tower,
                'apartment' => $s->apartment,
                'conjunto' => $nombres[$s->complex_id] ?? null,
                'expires_at' => $s->expires_at->toIso8601String(),
            ])->values(),
            'residencia' => $residencia,
        ]);
    }

    /** @param  list<mixed>  $estados */
    private function residencia(array $estados): ?string
    {
        // La app avisa «tu residencia está por confirmar» mientras ninguna esté confirmada.
        $orden = [ComplexUnitMembership::CONFIRMADA, ComplexUnitMembership::PENDIENTE, ComplexUnitMembership::RECHAZADA];

        foreach ($orden as $e) {
            if (in_array($e, $estados, true)) {
                return ComplexUnitMembership::EN_LA_API[$e];
            }
        }

        return null;
    }

    public function responder(ResponderVisitaRequest $request, int $id)
    {
        $solicitud = SolicitudDeEntrada::find($id);
        $userId = (int) $request->user()->user_id;

        // 404 también a quien no vive ahí: no se confirma que exista.
        if (! $solicitud || ! $this->residentes->esResidente($userId, $solicitud)) {
            return response()->json(['message' => 'Esa visita no es para tu apartamento.'], 404);
        }

        $estado = $solicitud->estadoVigente();

        if ($estado !== SolicitudDeEntrada::PENDIENTE) {
            return response()->json([
                'message' => match ($estado) {
                    SolicitudDeEntrada::VENCIDA => 'Ya pasó el tiempo para contestar. Si sigue en la portería, el celador te llamará.',
                    default => 'Alguien de tu apartamento ya contestó.',
                },
                'state' => $estado,
            ], 409);
        }

        // Se actualiza solo si sigue pendiente: dos residentes a la vez no se pisan.
        $nuevo = $request->validated('decision') === 'si'
            ? SolicitudDeEntrada::AUTORIZADA
            : SolicitudDeEntrada::RECHAZADA;

        $cambiadas = SolicitudDeEntrada::where('id', $solicitud->id)
            ->where('status', SolicitudDeEntrada::estadoV3(SolicitudDeEntrada::PENDIENTE))
            ->update(['status' => SolicitudDeEntrada::estadoV3($nuevo), 'answered_by' => $userId, 'answered_at' => now()]);

        if (! $cambiadas) {
            return response()->json(['message' => 'Alguien de tu apartamento ya contestó.'], 409);
        }

        AvisosAtendidos::visita((int) $solicitud->id);
        $this->anunciar($solicitud, $nuevo, $userId);

        return response()->json([
            'message' => $nuevo === SolicitudDeEntrada::AUTORIZADA
                ? 'Le avisamos al celador que puede entrar.'
                : 'Le avisamos al celador que no entra.',
            'state' => $nuevo,
        ]);
    }

    // Nada de esto puede tumbar la respuesta: ya quedó guardada.
    private function anunciar(SolicitudDeEntrada $s, string $estado, int $quienContesto): void
    {
        $nombre = (string) (DB::table('users')->where('id', $quienContesto)->value('name') ?? 'Un residente');
        $residentes = $this->residentes->residentesDe($s->complex_unit_id);

        try {
            broadcast(new VisitaRespondida(
                destinatarios: $residentes->push((int) $s->requested_by)->filter()->values()->all(),
                solicitudId: $s->id,
                estado: $estado,
                respondioId: $quienContesto,
                respondioNombre: $nombre,
            ));
        } catch (\Throwable $e) {
            Log::warning('No se pudo anunciar la respuesta de la visita', [
                'solicitud_id' => $s->id,
                'error' => $e->getMessage(),
            ]);
        }

        $paso = $estado === SolicitudDeEntrada::AUTORIZADA ? 'dejó entrar a' : 'no dejó entrar a';

        foreach ($residentes as $otro) {
            if ((int) $otro === $quienContesto || (int) $otro === (int) $s->requested_by) {
                continue;
            }

            Avisos::para(
                $otro,
                'visita_respondida',
                "{$nombre} {$paso} {$s->visitor_name}.",
                ['solicitud_id' => $s->id],
                entrega: ['etiqueta' => "visita-{$s->id}"],
            );
        }
    }
}
