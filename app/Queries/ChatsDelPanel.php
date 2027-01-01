<?php

declare(strict_types=1);

namespace App\Queries;

use App\Services\Identidad\RolesDelUsuario;
use App\Support\RangoDeFechas;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * LAS LECTURAS DE CONVERSACIONES DEL PANEL INTERNO.
 *
 * §12 pide las consultas complejas en `Queries/`. Esto eran CUATRO consultas
 * que se cruzan en memoria, con tres agregados y un `GROUP BY`, escritas
 * dentro de `ChatsApiController`.
 *
 * NO CAMBIA NI UNA COMA. Se mueven con sus dos comentarios, y los dos cuentan
 * una decisión que no es obvia: por qué el último mensaje se trae en dos
 * consultas en vez de una por chat, y por qué una pre-orden se resume en vez
 * de enseñarse cruda.
 */
class ChatsDelPanel
{
    /**
     * Cada conversación con sus participantes, sus cifras y su último mensaje.
     *
     * `stdClass` y no `object`: los genéricos de `Collection` son INVARIANTES,
     * así que `Collection<int, object>` NO acepta un
     * `Collection<int, stdClass>`.
     *
     * @return Collection<int, stdClass>
     */
    public function listado(?array $rango = null): Collection
    {
        $chats = DB::table('chats as c')
            ->leftJoin('messages as m', 'm.chat_id', '=', 'c.id')
            // Una conversación vieja que se reabrió en el periodo es del periodo: cuenta el movimiento.
            ->when($rango, fn ($q) => $q->where(fn ($w) => $w
                ->whereExists(fn ($s) => RangoDeFechas::recortar(
                    $s->from('messages as mr')->whereColumn('mr.chat_id', 'c.id')->selectRaw('1'),
                    $rango, 'mr.created_at',
                ))
                ->orWhere(fn ($n) => RangoDeFechas::recortar($n, $rango, 'c.created_at'))))

            ->groupBy('c.id', 'c.type', 'c.created_at')
            // En PostgreSQL los nulos van primero al bajar: el chat sin mensajes queda al final, como en MySQL.
            ->orderByRaw('MAX(m.created_at) DESC NULLS LAST')
            ->get([
                'c.id as chat_id', 'c.type', 'c.created_at',
                DB::raw('COUNT(m.id) as messages_count'),
                DB::raw('MAX(m.created_at) as last_at'),
                // Desde la tabla de preórdenes: ya no se busca dentro del texto de cada mensaje.
                DB::raw('(SELECT COUNT(*) FROM preorders p WHERE p.chat_id = c.id) as preorders_count'),
            ]);

        $participantes = DB::table('chat_participants as cp')
            ->leftJoin('users as u', 'u.id', '=', 'cp.user_id')
            ->get(['cp.chat_id', 'u.id as user_id', 'u.name', DB::raw(RolesDelUsuario::sqlDelRol('u.id').' as rol'),
                DB::raw(RolesDelUsuario::sqlEsAdministradorDeTienda('u.id').' as administra_tienda')])
            ->groupBy('chat_id');

        // El último mensaje de cada chat, sin N+1: se trae el máximo id por
        // chat y luego esos mensajes en una sola consulta.
        $ultimosIds = DB::table('messages')
            ->selectRaw('MAX(id) as id')
            ->groupBy('chat_id')
            ->pluck('id');

        $ultimos = DB::table('messages')
            ->whereIn('id', $ultimosIds)
            ->get(['chat_id', 'content'])
            ->keyBy('chat_id');

        return $chats->map(function ($c) use ($participantes, $ultimos) {
            $c->participants = ($participantes[$c->chat_id] ?? collect())->values();
            $contenido = $ultimos[$c->chat_id]->content ?? null;
            // Una pre-orden es JSON: crudo no dice nada, así que se resume con lo que pidió.
            $c->last_message = $contenido && str_starts_with(trim($contenido), '{')
                ? self::resumenDePreorden($contenido)
                : $contenido;

            return $c;
        });
    }

    // «Preorden: Arroz blanco 500 g ×2, Leche…»: corto, para que quepa en la fila de la lista.
    public static function resumenDePreorden(string $json): string
    {
        $items = json_decode($json, true)['items'] ?? null;
        if (! is_array($items) || $items === []) {
            return 'Preorden';
        }

        $partes = array_map(function ($i) {
            $cantidad = (float) ($i['quantity'] ?? 1);
            $cuanto = $cantidad == 1.0 ? '' : ' ×'.rtrim(rtrim(number_format($cantidad, 2, ',', ''), '0'), ',');

            return trim((string) ($i['name'] ?? 'Producto')).$cuanto;
        }, array_filter($items, 'is_array'));
        $texto = 'Preorden: '.implode(', ', $partes);

        return mb_strlen($texto) > 60 ? rtrim(mb_substr($texto, 0, 59)).'…' : $texto;
    }

    /** Si esa conversación existe. El 404 lo decide el controlador. */
    public function existe(int|string $chatId): bool
    {
        return DB::table('chats')->where('id', $chatId)->exists();
    }

    /**
     * Los mensajes de una conversación, con el nombre de quien los escribió.
     *
     * @return Collection<int, stdClass>
     */
    public function mensajes(int|string $chatId): Collection
    {
        return DB::table('messages as m')
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.chat_id', $chatId)
            ->orderBy('m.id')
            ->get(['m.id as message_id', 'm.chat_id', 'm.user_id', 'm.role_id', 'm.content', 'm.created_at', 'u.name as user_name',
                // El mensaje guarda el rol 2 también para el equipo: quien no es dueño se dice aparte.
                DB::raw(RolesDelUsuario::sqlEsAdministradorDeTienda('m.user_id').' as administra_tienda')])
            // `role_id` es el id del catálogo V3; el panel sigue leyendo el número de rol de la app.
            ->each(fn ($m) => $m->role_id = app(RolesDelUsuario::class)->rolDeLaV3((int) $m->role_id));
    }
}
