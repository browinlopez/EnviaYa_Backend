<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\MessageSent;
use App\Events\ReciboDelChat;
use App\Models\Chat\Chat;
use App\Models\Chat\ChatParticipant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Entregado y visto: hasta qué mensaje llegó cada persona. Nunca retrocede.
class RecibosDelChat
{
    // Al abrir la lista tras días sin entrar, solo se anuncian los más recientes.
    private const ANUNCIOS_POR_LISTA = 10;

    public function __construct(private readonly NegocioDelUsuario $negocios) {}

    // Quien administra la tienda lee por ella aunque el participante sea otro dueño.
    public function participanteDe(Chat $chat, int $userId): ?int
    {
        $personas = ChatParticipant::where('chat_id', $chat->chat_id)->pluck('user_id')->map(fn ($id) => (int) $id);
        if ($personas->contains($userId)) {
            return $userId;
        }
        if ($chat->busines_id === null || ! $this->negocios->entraAlPanel($userId, $chat->busines_id)) {
            return null;
        }

        return $personas->first(fn (int $id) => $this->negocios->administra($id, $chat->busines_id));
    }

    public function leido(int $chatId, int $userId, ?int $hasta = null): void
    {
        if ($this->avanzar($chatId, $userId, $hasta, true)) {
            $this->anunciar($chatId, $userId);
        }
        AvisosAtendidos::delChat($chatId, $userId);
    }

    public function entregado(int $chatId, int $userId, ?int $hasta = null): void
    {
        if ($this->avanzar($chatId, $userId, $hasta, false)) {
            $this->anunciar($chatId, $userId);
        }
    }

    // Si la persona pudo pedir su lista, todo lo que hay en ella ya le llegó.
    /** @param  list<int>  $chats */
    public function listaEntregada(array $chats, int $userId): void
    {
        if ($chats === []) {
            return;
        }

        $marcas = implode(',', array_fill(0, count($chats), '?'));
        $avanzaron = DB::select("UPDATE chat_participants p SET last_delivered_message_id = u.ultimo
            FROM (SELECT chat_id, MAX(id) AS ultimo FROM messages WHERE chat_id IN ({$marcas}) GROUP BY chat_id) u
            WHERE p.chat_id = u.chat_id AND p.user_id = ? AND COALESCE(p.last_delivered_message_id, 0) < u.ultimo
            RETURNING p.chat_id, u.ultimo", [...$chats, $userId]);

        collect($avanzaron)->sortByDesc('ultimo')->take(self::ANUNCIOS_POR_LISTA)
            ->each(fn ($f) => $this->anunciar((int) $f->chat_id, $userId));
    }

    private function avanzar(int $chatId, int $userId, ?int $hasta, bool $leyo): bool
    {
        // El tope es el último que existe: un número inventado no marca los que faltan por llegar.
        $ultimo = DB::table('messages')->where('chat_id', $chatId)->when($hasta !== null, fn ($q) => $q->where('id', '<=', $hasta))->max('id');
        if ($ultimo === null) {
            return false;
        }

        $columna = $leyo ? 'last_read_message_id' : 'last_delivered_message_id';
        $cambios = ['last_delivered_message_id' => DB::raw('GREATEST(COALESCE(last_delivered_message_id, 0), '.(int) $ultimo.')')];
        if ($leyo) {
            $cambios['last_read_message_id'] = $ultimo;
        }

        return DB::table('chat_participants')->where('chat_id', $chatId)->where('user_id', $userId)
            ->where(fn ($q) => $q->whereNull($columna)->orWhere($columna, '<', $ultimo))->update($cambios) > 0;
    }

    private function anunciar(int $chatId, int $userId): void
    {
        $filas = DB::table('chat_participants')->where('chat_id', $chatId)
            ->get(['user_id', 'last_read_message_id', 'last_delivered_message_id']);
        $mia = $filas->firstWhere('user_id', $userId);
        if ($mia === null) {
            return;
        }

        try {
            broadcast(new ReciboDelChat(
                $chatId, $userId, (int) $mia->last_delivered_message_id, (int) $mia->last_read_message_id,
                $filas->pluck('user_id')->map(fn ($id) => (int) $id)->values()->all(), MessageSent::tiendaDelChat($chatId),
            ));
        } catch (\Throwable $e) {
            Log::warning('No se pudo anunciar el recibo del chat', ['chat_id' => $chatId, 'error' => $e->getMessage()]);
        }
    }
}
