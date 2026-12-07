<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Chat\Chat;
use App\Models\Chat\ChatParticipant;
use App\Models\Chat\Message;
use App\Models\Chat\Preorden;
use App\Models\Chat\PreordenEvento;
use App\Models\Order\OrdersSales;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// La preorden vive en su tabla; la tarjeta del chat es la copia que la app pinta.
class PreordenDelChat
{
    public const PENDIENTE = 'pending';

    public const CONFIRMADA = 'confirmed';

    public const CANCELADA = 'cancelled';

    public const PAGADA = 'paid';

    public function __construct(
        private readonly NegocioDelUsuario $negocios,
        private readonly DescuentoPorPromocion $promociones,
    ) {}

    /** @return array<string, mixed>|null */
    public static function tarjeta(?string $contenido): ?array
    {
        $texto = trim((string) $contenido);
        if (! str_starts_with($texto, '{')) {
            return null;
        }
        $datos = json_decode($texto, true);

        return is_array($datos) && ($datos['type'] ?? null) === 'preorder' ? $datos : null;
    }

    /** @param  array<string, mixed>  $t */
    public static function deQuien(array $t): string
    {
        // Las tarjetas viejas no dicen de quién son: todas las armaba el negocio.
        return ($t['de'] ?? 'negocio') === 'cliente' ? 'cliente' : 'negocio';
    }

    /** @param  array<int, array<string, mixed>>  $items */
    public static function total(array $items): float
    {
        return round(array_sum(array_map(fn (array $i) => self::importe($i), $items)), 2);
    }

    /** @param  array<string, mixed>  $i */
    public static function importe(array $i): float
    {
        $precio = (float) ($i['price'] ?? 0);
        if (($i['pedido_por'] ?? null) === 'valor') {
            return (float) ($i['requested_value'] ?? 0);
        }
        if (($i['pedido_por'] ?? null) === 'cantidad' && isset($i['requested_qty'])) {
            return $precio * (float) $i['requested_qty'];
        }

        return $precio * (float) ($i['quantity'] ?? 0);
    }

    /** La fila de la preorden; una tarjeta de antes se pasa a la tabla la primera vez que se usa. */
    public function fila(Message $m, bool $bloquear = false): ?Preorden
    {
        $consulta = Preorden::where('message_id', $m->message_id);
        $fila = ($bloquear ? $consulta->lockForUpdate() : $consulta)->first();
        if ($fila !== null) {
            return $fila;
        }
        $t = self::tarjeta((string) $m->content);

        return $t === null ? null : $this->crearFila($m, $t, (int) $m->user_id, 'migrada');
    }

    /** Recién mandada la tarjeta: nace su fila y la tarjeta queda con el total del servidor. */
    public function registrar(Message $m): void
    {
        $t = self::tarjeta((string) $m->content);
        if ($t === null) {
            return;
        }
        $this->copiarALaTarjeta($m, $this->crearFila($m, $t, (int) $m->user_id, 'creada'), $t);
    }

    /** @param  array<string, mixed>  $t */
    private function crearFila(Message $m, array $t, int $autor, string $accion): Preorden
    {
        $de = self::deQuien($t);
        $items = array_values($t['items'] ?? []);
        $fila = Preorden::create([
            'chat_id' => $m->chat_id,
            'message_id' => $m->message_id,
            'busines_id' => Chat::whereKey($m->chat_id)->value('busines_id'),
            'buyer_user_id' => $de === 'cliente' ? $autor : ChatParticipant::where('chat_id', $m->chat_id)
                ->where('role_id', 1)->value('user_id'),
            'created_by' => $autor,
            'de' => $de,
            'status' => $t['status'] ?? self::PENDIENTE,
            'items' => $items,
            'total' => self::total($items),
            'ajustada' => (bool) ($t['ajustada'] ?? false),
            'order_id' => $t['order_id'] ?? null,
        ]);
        $this->anotar($fila, $autor, $accion, null, ['status' => $fila->status, 'total' => (float) $fila->total]);

        return $fila;
    }

    /** @param  array<string, mixed>  $t */
    private function copiarALaTarjeta(Message $m, Preorden $f, array $t): void
    {
        $subtotal = (float) $f->total;
        $descuento = $this->descuentoDe($f, $subtotal);
        unset($t['subtotal'], $t['descuento']);
        $m->content = json_encode([
            ...$t,
            'preorden_id' => $f->id,
            'status' => $f->status,
            'items' => $f->items,
            ...($descuento > 0 ? ['subtotal' => $subtotal, 'descuento' => $descuento] : []),
            'total' => round($subtotal - $descuento, 2),
            'ajustada' => $f->ajustada,
            ...($f->order_id ? ['order_id' => $f->order_id] : []),
        ]);
        $m->save();
    }

    // Decisión del dueño (2026-12-06): la tarjeta enseña la promoción que el pedido cobrará al pagarla.
    private function descuentoDe(Preorden $f, float $subtotal): float
    {
        if ($f->order_id !== null) {
            return round((float) DB::table('orderssales')->where('orderSales_id', $f->order_id)->value('discount'), 2);
        }

        $items = array_values((array) $f->items);
        $deLista = DB::table('products_business')->where('busines_id', $f->busines_id)
            ->whereIn('products_id', array_map(fn (array $i) => (int) ($i['product_id'] ?? 0), $items))->pluck('price', 'products_id');
        $aMano = self::preciosAMano($deLista, ['items' => $items]);
        $conPromocion = array_filter($items, fn (array $i) => ! in_array((int) ($i['product_id'] ?? 0), $aMano, true));
        $lineas = array_map(fn (array $i) => ['product_id' => (int) ($i['product_id'] ?? 0),
            'amount' => (int) ($i['quantity'] ?? 0), 'pedido_por' => $i['pedido_por'] ?? null], array_values($conPromocion));
        $precios = collect($items)->mapWithKeys(fn (array $i) => [(int) ($i['product_id'] ?? 0) => (float) ($i['price'] ?? 0)]);

        return round(min($subtotal, (float) $this->promociones->paraElCarrito((int) $f->busines_id, $lineas, $precios)['descuento']), 2);
    }

    /**
     * @param  array<string, mixed>|null  $antes
     * @param  array<string, mixed>|null  $despues
     */
    private function anotar(Preorden $f, ?int $quien, string $accion, ?array $antes, ?array $despues): void
    {
        PreordenEvento::create([
            'preorder_id' => $f->id, 'user_id' => $quien, 'accion' => $accion, 'antes' => $antes, 'despues' => $despues,
        ]);
    }

    // Guarda la respuesta ya validada por `responder`: fila, historial y copia en la tarjeta.
    /** @param  array<string, mixed>  $nueva */
    public function aplicar(Message $m, array $nueva, int $yo): void
    {
        $fila = $this->fila($m, true);
        if ($fila === null) {
            return;
        }
        $antes = ['status' => $fila->status, 'items' => $fila->items, 'total' => (float) $fila->total];
        $confirmada = $nueva['status'] === self::CONFIRMADA;

        $fila->fill([
            'status' => $nueva['status'],
            'items' => array_values($nueva['items'] ?? $fila->items),
            'total' => self::total($nueva['items'] ?? $fila->items),
            'ajustada' => (bool) ($nueva['ajustada'] ?? $fila->ajustada),
            'confirmed_at' => $confirmada ? now() : $fila->confirmed_at,
            'cancelled_at' => $confirmada ? $fila->cancelled_at : now(),
        ])->save();

        $accion = $confirmada ? ($fila->ajustada ? 'ajustada' : 'confirmada') : 'cancelada';
        $this->anotar($fila, $yo, $accion, $antes, ['status' => $fila->status, 'items' => $fila->items, 'total' => (float) $fila->total]);
        $this->copiarALaTarjeta($m, $fila, $nueva);
    }

    /** @param  array<string, mixed>  $t */
    public function puedeMandar(User $quien, ?int $negocioId, array $t): bool
    {
        if ($negocioId === null) {
            return false;
        }

        return self::deQuien($t) === 'cliente'
            ? (int) $quien->rol === 1
            : $this->negocios->administra((int) $quien->user_id, $negocioId);
    }

    /**
     * @param  array<string, mixed>  $despues
     * @return array<string, mixed>|string La tarjeta nueva, o el motivo del rechazo.
     */
    public function responder(Message $m, int $yo, array $despues): array|string
    {
        $antes = self::tarjeta((string) $m->content);
        $fila = $antes === null ? null : $this->fila($m);
        if ($antes === null || $fila === null) {
            return 'no_es_preorden';
        }
        if (! ChatParticipant::where('chat_id', $m->chat_id)->where('user_id', $yo)->exists()) {
            return 'ajena';
        }
        // Manda la fila, no lo que diga la tarjeta: la tarjeta es solo su copia.
        if ($fila->status !== self::PENDIENTE) {
            return 'cerrada';
        }
        $antes = [...$antes, 'items' => $fila->items];

        $estado = $despues['status'] ?? null;
        if (! in_array($estado, [self::CONFIRMADA, self::CANCELADA], true)) {
            return 'estado_invalido';
        }

        $negocioId = Chat::whereKey($m->chat_id)->value('busines_id');
        $esDelNegocio = $negocioId !== null && $this->negocios->administra($yo, (int) $negocioId);

        if (self::deQuien($antes) === 'negocio') {
            // La del negocio la contesta el cliente, y solo cambia el estado.
            return $esDelNegocio || ! $this->igualSinEstado($antes, $despues)
                ? 'no_permitido'
                : [...$antes, 'status' => $estado];
        }

        if ((int) $m->user_id === $yo) {
            // Quien la armó solo puede retirarla mientras espera.
            return $estado === self::CANCELADA && $this->igualSinEstado($antes, $despues)
                ? [...$antes, 'status' => $estado]
                : 'no_permitido';
        }

        if (! $esDelNegocio) {
            return 'no_permitido';
        }

        $items = $this->ajustar($antes['items'] ?? [], $despues['items'] ?? $antes['items'] ?? []);
        if (is_string($items)) {
            return $items;
        }

        return [
            ...$antes,
            'status' => $estado,
            'items' => $items,
            'total' => self::total($items),
            'ajustada' => $items != ($antes['items'] ?? []),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $antes
     * @param  array<int, array<string, mixed>>  $despues
     * @return array<int, array<string, mixed>>|string
     */
    private function ajustar(array $antes, array $despues): array|string
    {
        $pedidas = collect($antes)->keyBy(fn ($i) => (int) ($i['product_id'] ?? 0));
        $quedan = [];

        foreach ($despues as $i) {
            $original = $pedidas->get((int) ($i['product_id'] ?? 0));
            // Solo lo que el cliente pidió: el negocio no le agrega cosas que no pidió.
            if ($original === null) {
                return 'producto_no_pedido';
            }
            $cantidad = (float) ($i['quantity'] ?? 0);
            if ($cantidad <= 0 || $cantidad > (float) ($original['quantity'] ?? 0)) {
                return 'cantidad_invalida';
            }
            $precio = (float) ($i['price'] ?? 0);
            if ($precio <= 0) {
                return 'precio_invalido';
            }
            $quedan[] = [...$original, 'quantity' => $i['quantity'], 'price' => $precio];
        }

        return $quedan === [] ? 'sin_productos' : $quedan;
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function igualSinEstado(array $a, array $b): bool
    {
        // Lo que cuenta son productos, cantidades y precios; el resto lo pone el servidor.
        $lineas = fn (array $c) => collect($c['items'] ?? [])
            ->map(fn ($i) => [(int) ($i['product_id'] ?? 0), (float) ($i['quantity'] ?? 0), (float) ($i['price'] ?? 0)])
            ->sort()->values()->all();

        return $lineas($a) === $lineas($b);
    }

    /**
     * @param  array<int, array<string, mixed>>  $productos
     * @return array{0: Message, 1: array<string, mixed>}|string
     */
    public function paraPagar(int $messageId, int $compradorId, int $negocioId, array $productos): array|string
    {
        $m = Message::whereKey($messageId)->lockForUpdate()->first();
        $t = $m ? self::tarjeta((string) $m->content) : null;
        if ($m === null || $t === null) {
            return 'preorden_ajena';
        }

        $chat = Chat::whereKey($m->chat_id)->first();
        $esSuya = $chat && (int) $chat->busines_id === $negocioId
            && ChatParticipant::where('chat_id', $chat->chat_id)->where('user_id', $compradorId)->exists();
        if (! $esSuya) {
            return 'preorden_ajena';
        }

        $fila = $this->fila($m, true);
        if ($fila === null) {
            return 'preorden_ajena';
        }
        $t = [...$t, 'items' => $fila->items];
        $estado = $fila->status;
        // Un cobro en línea a medias o rechazado se reintenta sobre el mismo pedido: no es pagar dos veces.
        $pedido = $fila->order_id ? OrdersSales::find((int) $fila->order_id) : null;
        $sinPago = $pedido !== null && in_array($pedido->payment_state, OrdersSales::SIN_PAGO, true);
        if ($estado === self::PAGADA && ! $sinPago) {
            return 'preorden_pagada';
        }
        if ($estado === self::PAGADA) {
            return [$m, $t];
        }
        if ($estado !== self::CONFIRMADA) {
            return 'preorden_sin_confirmar';
        }

        // Se paga exactamente lo confirmado: ni más productos ni más cantidad.
        if (! $this->esLoPactado(collect($t['items'] ?? []), collect($productos))) {
            return 'preorden_distinta';
        }

        return [$m, $t];
    }

    // Sumado por producto: repetir una línea no suma unidades ni peso al precio pactado.
    /**
     * @param  Collection<int, array<string, mixed>>  $pactado
     * @param  Collection<int, array<string, mixed>>  $pide
     */
    private function esLoPactado(Collection $pactado, Collection $pide): bool
    {
        $pactado = $pactado->groupBy(fn ($i) => (int) $i['product_id']);
        $pide = $pide->groupBy(fn ($p) => (int) $p['product_id']);

        if ($pactado->keys()->sort()->values()->all() !== $pide->keys()->sort()->values()->all()) {
            return false;
        }

        foreach ($pide as $id => $lineas) {
            $items = $pactado[$id];

            if ($lineas->sum(fn ($p) => (int) $p['amount']) !== $items->sum(fn ($i) => (int) ceil((float) $i['quantity']))) {
                return false;
            }

            // Al peso se cobra lo pedido en plata o en peso, no las unidades: tampoco pasa de lo pactado.
            $precio = (float) ($items->first()['price'] ?? 0);
            $alPeso = $lineas->sum(fn ($p) => match (true) {
                ($p['pedido_por'] ?? null) === 'valor' => (float) ($p['requested_value'] ?? 0),
                isset($p['requested_qty']) => $precio * (float) $p['requested_qty'],
                default => 0.0,
            });

            if ($alPeso > $items->sum(fn ($i) => self::importe($i)) + 1) {
                return false;
            }
        }

        return true;
    }

    // Como en el mostrador: el precio distinto al de lista lo puso el dueño y no lleva promoción.
    /**
     * @param  Collection<int|string, mixed>  $deLista  producto => precio de lista
     * @param  array<string, mixed>  $t
     * @return list<int>
     */
    public static function preciosAMano(Collection $deLista, array $t): array
    {
        $ids = [];
        foreach ($t['items'] ?? [] as $i) {
            $id = (int) ($i['product_id'] ?? 0);
            $precio = round((float) ($i['price'] ?? 0), 2);
            if ($precio > 0 && $deLista->has($id) && $precio !== round((float) $deLista[$id], 2)) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  Collection<int|string, mixed>  $precios
     * @param  array<string, mixed>  $t
     * @return Collection<int|string, mixed>
     */
    public static function conPreciosPactados(Collection $precios, array $t): Collection
    {
        $pactados = clone $precios;
        foreach ($t['items'] ?? [] as $i) {
            $id = (int) ($i['product_id'] ?? 0);
            // Solo lo que el negocio sí vende: un precio pactado no revive un producto retirado.
            if ($pactados->has($id) && (float) ($i['price'] ?? 0) > 0) {
                $pactados->put($id, (float) $i['price']);
            }
        }

        return $pactados;
    }

    public static function respuestaQueNoSePaga(string $motivo, int $messageId): JsonResponse
    {
        $mensajes = [
            'preorden_sin_confirmar' => 'El negocio todavía no confirma tu pedido. Espéralo en el chat.',
            'preorden_pagada' => 'Ese pedido ya se pagó.',
            'preorden_distinta' => 'Lo que vas a pagar no es lo que confirmó el negocio.',
        ];

        return response()->json([
            'message' => $mensajes[$motivo] ?? 'Ese pedido no es tuyo.',
            'reason' => $motivo,
            'chat_id' => Message::whereKey($messageId)->value('chat_id'),
        ], 409);
    }

    /** @param  array<string, mixed>  $t */
    public function marcarPagada(Message $m, array $t, int $orderId): void
    {
        $fila = $this->fila($m, true);
        if ($fila === null) {
            return;
        }
        $antes = ['status' => $fila->status, 'order_id' => $fila->order_id];
        $fila->fill(['status' => self::PAGADA, 'order_id' => $orderId, 'paid_at' => now()])->save();
        $this->anotar($fila, $fila->buyer_user_id, 'pagada', $antes, ['status' => self::PAGADA, 'order_id' => $orderId]);
        $this->copiarALaTarjeta($m, $fila, $t);
    }
}
