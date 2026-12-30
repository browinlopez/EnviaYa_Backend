<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\MessageSent;
use App\Models\Chat\Chat;
use App\Models\Chat\ChatParticipant;
use App\Models\Chat\Message;
use App\Models\Chat\Preorden;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// La preorden confirmada que no se paga en una hora se anula sola, y el cliente recibe el aviso.
class PreordenesVencidas
{
    public const MINUTOS = 60;

    public const AVISO = 'Tu pedido se anuló porque pasó 1 hora sin pagar. Si aún lo quieres, escríbenos.';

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

        return $anuladas;
    }

    private function anular(int $messageId): bool
    {
        [$tarjeta, $aviso, $tienda] = DB::transaction(function () use ($messageId) {
            $m = Message::whereKey($messageId)->lockForUpdate()->first();

            if ($m === null || ! $this->preordenes->vencer($m)) {
                return [null, null, null];
            }

            $fila = Preorden::where('message_id', $m->id)->first();
            $tienda = ChatParticipant::where('chat_id', $m->chat_id)
                ->where('user_id', '!=', (int) $fila?->buyer_user_id)->value('user_id');
            $autor = $tienda === null ? null : User::find((int) $tienda);
            $aviso = $autor === null ? null : Message::create([
                'chat_id' => $m->chat_id,
                'user_id' => $autor->user_id,
                'role_id' => $autor->rol,
                'content' => self::AVISO,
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
