<?php

declare(strict_types=1);

namespace App\Http\Controllers\User;

use App\Events\VisitaRespondida;
use App\Http\Controllers\Controller;
use App\Http\Requests\User\ResponderVisitaRequest;
use App\Models\Conjunto\SolicitudDeEntrada;
use App\Models\User\UserAddress;
use App\Services\AutorizacionDelResidente;
use App\Services\Avisos;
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

        $direcciones = DB::table('user_address')
            ->where('user_id', $userId)
            ->where('state', 1)
            ->whereNotNull('complex_id')
            ->get(['complex_id', 'tower', 'apartment', 'residency_state']);

        $suyas = $direcciones->where('residency_state', UserAddress::RESIDENCIA_CONFIRMADA);
        $residencia = $this->residencia($direcciones->pluck('residency_state')->all());

        if ($suyas->isEmpty()) {
            return response()->json(['data' => [], 'residencia' => $residencia]);
        }

        $solicitudes = SolicitudDeEntrada::query()
            ->where('state', SolicitudDeEntrada::PENDIENTE)
            ->where('expires_at', '>', now())
            ->where(function ($q) use ($suyas) {
                foreach ($suyas as $d) {
                    $q->orWhere(fn ($w) => $w
                        ->where('complex_id', $d->complex_id)
                        ->whereRaw('LOWER(TRIM(tower)) = ?', [mb_strtolower(trim((string) $d->tower))])
                        ->whereRaw('LOWER(TRIM(apartment)) = ?', [mb_strtolower(trim((string) $d->apartment))]));
                }
            })
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        $nombres = DB::table('residential_complexes')
            ->whereIn('complex_id', $solicitudes->pluck('complex_id'))
            ->pluck('name', 'complex_id');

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
        $orden = [UserAddress::RESIDENCIA_CONFIRMADA, UserAddress::RESIDENCIA_PENDIENTE, UserAddress::RESIDENCIA_RECHAZADA];

        foreach ($orden as $e) {
            if (in_array($e, $estados, true)) {
                return $e;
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
            ->where('state', SolicitudDeEntrada::PENDIENTE)
            ->update(['state' => $nuevo, 'answered_by' => $userId, 'answered_at' => now()]);

        if (! $cambiadas) {
            return response()->json(['message' => 'Alguien de tu apartamento ya contestó.'], 409);
        }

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
        $nombre = (string) (DB::table('user')->where('user_id', $quienContesto)->value('name') ?? 'Un residente');
        $residentes = $this->residentes->residentesDe($s->complex_id, $s->tower, $s->apartment);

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
