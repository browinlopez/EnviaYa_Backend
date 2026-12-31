<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\MessageSent;
use App\Models\Chat\Chat;
use App\Models\Chat\ChatParticipant;
use App\Models\Chat\Message;
use App\Models\Chat\Preorden;
use App\Models\Chat\PreordenEvento;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// La confirmada sin pagar en 1 hora y la pendiente sin respuesta en 2 se anulan solas, con aviso.
class PreordenesVencidas
{
    public const MINUTOS = 60;

    public const AVISO = 'Tu pedido se anuló porque pasó 1 hora sin pagar. Si aún lo quieres, escríbenos.';

    // Decisión del dueño (2026-12-29): recordatorio a los 15 minutos y se anula a las 2 horas.
    public const MINUTOS_PARA_RECORDAR = 15;

    public const MINUTOS_SIN_RESPUESTA = 120;

    // Las que llevan más de un día ya no se avisan: el aviso de algo tan viejo confunde.
    public const HORAS_PARA_AVISAR = 24;

    public const AVISO_SIN_RESPUESTA = 'Este pedido se anuló porque pasaron 2 horas sin respuesta. Si aún lo quieres, escríbenos.';

    public function __construct(private readonly PreordenDelChat $preordenes) {}

    public function barrer(): int
    {
        $anuladas = 0;
        // Confirmadas sin pagar, y las «pagadas» con un QR o enlace que nunca se cobró (venta escondida).
        $vencidas = Preorden::query()
            ->whereNotNull('confirmed_at')
            ->whereNotNull('message_id')
            ->where('confirmed_at', '<=', now()->subMinutes(self::MINUTOS))
            ->where(fn ($q) => $q->where('status', 'pending')->orWhere(fn ($q) => $q->where('status', 'confirmed')
                ->whereExists(fn ($s) => $s->from('sales')->whereColumn('sales.id', 'preorders.sale_id')
                    ->where('sales.status', 'draft')->selectRaw('1'))))
            ->orderBy('id')
            ->pluck('message_id');

        foreach ($vencidas as $messageId) {
            try {
                $anuladas += $this->anular((int) $messageId) ? 1 : 0;
            } catch (\Throwable $e) {
                // Una que falle no frena las demás: la próxima pasada la vuelve a intentar.
                Log::warning('No se pudo anular la preorden vencida', ['message_id' => $messageId, 'error' => $e->getMessage()]);
            }
        }

        $sinRespuesta = Preorden::where('status', 'pending')
            ->whereNull('confirmed_at')
            ->whereNotNull('message_id')
            ->where('updated_at', '<=', now()->subMinutes(self::MINUTOS_SIN_RESPUESTA))
            ->orderBy('id')
            ->get(['message_id', 'updated_at']);

        foreach ($sinRespuesta as $p) {
            $avisar = $p->updated_at !== null && $p->updated_at->gt(now()->subHours(self::HORAS_PARA_AVISAR));
            try {
                $anuladas += $this->anular((int) $p->message_id, true, $avisar) ? 1 : 0;
            } catch (\Throwable $e) {
                Log::warning('No se pudo anular la preorden sin respuesta', ['message_id' => $p->message_id, 'error' => $e->getMessage()]);
            }
        }

        $this->recordar();

        return $anuladas;
    }

    // A los 15 minutos, un push a quien le toca: la tienda si confirma, el cliente si contesta.
    public function recordar(): int
    {
        $recordadas = 0;
        $esperando = Preorden::where('status', 'pending')
            ->whereNull('confirmed_at')
            ->whereNotNull('message_id')
            ->whereBetween('updated_at', [now()->subMinutes(self::MINUTOS_SIN_RESPUESTA), now()->subMinutes(self::MINUTOS_PARA_RECORDAR)])
            ->whereNotExists(fn ($q) => $q->from('preorder_events as e')->whereColumn('e.preorder_id', 'preorders.id')
                ->where('e.action', 'recordatorio')->whereColumn('e.created_at', '>=', 'preorders.updated_at'))
            ->orderBy('id')
            ->get();

        foreach ($esperando as $p) {
            try {
                $this->recordarUna($p);
                $recordadas++;
            } catch (\Throwable $e) {
                Log::warning('No se pudo recordar la preorden', ['preorder_id' => $p->id, 'error' => $e->getMessage()]);
            }
        }

        return $recordadas;
    }

    private function recordarUna(Preorden $p): void
    {
        $chat = Chat::find($p->chat_id);
        $comprador = User::find((int) $p->buyer_user_id);
        $tienda = (string) (DB::table('businesses')->where('id', $p->business_id)->value('name') ?? '');
        $datos = ['chat_id' => $p->chat_id, 'business_id' => $p->business_id];

        if ($p->origin === 'cliente') {
            $nombre = (string) ($comprador->name ?? 'Un cliente');
            $tenderos = ChatParticipant::where('chat_id', $p->chat_id)->where('user_id', '!=', (int) $p->buyer_user_id)->pluck('user_id');
            foreach ($tenderos as $t) {
                Avisos::para((int) $t, 'preorden_sin_responder', "{$nombre} espera que confirmes su pedido.", $datos, titulo: 'Pedido por confirmar');
            }
        } elseif ($comprador !== null && $chat !== null) {
            Avisos::para((int) $comprador->user_id, 'preorden_sin_responder', 'Tu pedido está listo: revísalo y toca «Ir a pagar».', $datos,
                titulo: $tienda !== '' ? $tienda : 'Tu pedido está listo');
        }

        PreordenEvento::create([
            'preorder_id' => $p->id, 'user_id' => null, 'action' => 'recordatorio',
            'after_data' => ['para' => $p->origin === 'cliente' ? 'tienda' : 'cliente'],
        ]);
    }

    private function anular(int $messageId, bool $sinRespuesta = false, bool $avisar = true): bool
    {
        [$tarjeta, $aviso, $tienda] = DB::transaction(function () use ($messageId, $sinRespuesta, $avisar) {
            $m = Message::whereKey($messageId)->lockForUpdate()->first();
            $vencio = $m !== null && ($sinRespuesta ? $this->preordenes->vencerSinRespuesta($m) : $this->preordenes->vencer($m));

            if (! $vencio) {
                return [null, null, null];
            }

            $fila = Preorden::where('message_id', $m->id)->first();
            $tienda = ChatParticipant::where('chat_id', $m->chat_id)
                ->where('user_id', '!=', (int) $fila?->buyer_user_id)->value('user_id');
            $autor = $tienda === null ? null : User::find((int) $tienda);
            $aviso = $autor === null || ! $avisar ? null : Message::create([
                'chat_id' => $m->chat_id,
                'user_id' => $autor->user_id,
                'role_id' => $autor->rol,
                'content' => $sinRespuesta ? self::AVISO_SIN_RESPUESTA : self::AVISO,
                'created_at' => now(),
            ]);

            return [$m->refresh(), $aviso, $autor];
        });

        if ($tarjeta === null) {
            return false;
        }

        $this->anunciar($tarjeta, $aviso, $tienda);

        return true;
    }

    // Fuera de la transacción: un fallo al avisar no deshace la anulación.
    private function anunciar(Message $tarjeta, ?Message $aviso, ?User $tienda): void
    {
        try {
            broadcast(new MessageSent($tarjeta));
        } catch (\Throwable $e) {
            Log::warning('No se pudo anunciar la preorden vencida', ['error' => $e->getMessage()]);
        }

        $chat = Chat::find($tarjeta->chat_id);
        if ($aviso === null || $tienda === null || $chat === null) {
            return;
        }

        $otros = ChatParticipant::where('chat_id', $chat->chat_id)->where('user_id', '!=', $tienda->user_id)->pluck('user_id');
        foreach ($otros as $otro) {
            app(AnuncioDeMensaje::class)->anunciar($aviso, $chat, $tienda, (int) $otro);
        }
    }
}
