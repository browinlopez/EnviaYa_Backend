<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\MessageSent;
use App\Exceptions\ProductoAgotado;
use App\Models\Chat\Chat;
use App\Models\Chat\ChatParticipant;
use App\Models\Chat\LineaDePreorden;
use App\Models\Chat\Message;
use App\Models\Chat\Preorden;
use App\Models\Chat\PreordenEvento;
use App\Models\Order\OrdersSales;
use App\Models\Product\ProductBusiness;
use App\Models\User;
use App\Services\Identidad\RolesDelUsuario;
use App\Services\Inventario\VentaConInventario;
use App\Services\Ventas\CicloDeLaVenta;
use App\Support\Pesos;
use App\Support\Texto;
use App\Support\UnidadDeVenta;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// ADR-005 §4: la preorden vive en sus tablas; la tarjeta del chat es la copia que pinta la app.
class PreordenDelChat
{
    public const PENDIENTE = 'pending';

    public const CONFIRMADA = 'confirmed';

    public const CANCELADA = 'cancelled';

    public const PAGADA = 'paid';

    // Tope de unidades por línea al ajustar: una cifra absurda es un dedo que se resbaló.
    private const MAXIMO_POR_LINEA = 999;

    public function __construct(
        private readonly NegocioDelUsuario $negocios,
        private readonly CuentaDeLaPreorden $cuenta,
        private readonly EconomiaDelPedido $economia,
        private readonly VentaConInventario $inventario,
        private readonly PesajeDeLaPreorden $pesaje,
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

    // En la tarjeta `quantity` cuenta toques; al peso se guardan el peso pedido y la plata pactada.
    /**
     * @param  array<string, mixed>  $i
     * @return array{quantity: float, unit_price: float, requested_by_unit: string|null, agreed_amount: float|null}
     */
    public static function lineaPactada(array $i): array
    {
        $precio = max(0, round((float) ($i['price'] ?? 0), 2));
        $como = $i['pedido_por'] ?? null;

        if ($como !== 'valor' && ($como !== 'cantidad' || ! isset($i['requested_qty']))) {
            $toques = (float) ($i['quantity'] ?? 0);

            return ['quantity' => $toques > 0 ? $toques : 1.0, 'unit_price' => $precio, 'requested_by_unit' => null, 'agreed_amount' => null];
        }

        $importe = max(0.0, round(self::importe($i), 2));
        $peso = $como === 'valor' ? ($precio > 0 ? $importe / $precio : 0) : (float) $i['requested_qty'];

        return ['quantity' => max(0.001, round($peso, 3)), 'unit_price' => $precio, 'requested_by_unit' => $como, 'agreed_amount' => $importe];
    }

    // La fila de la preorden; una tarjeta sin fila se pasa a las tablas la primera vez que se usa.
    public function fila(Message $m, bool $bloquear = false): ?Preorden
    {
        $consulta = Preorden::where('message_id', $m->id);
        $fila = ($bloquear ? $consulta->lockForUpdate() : $consulta)->first();

        if ($fila !== null) {
            return $fila;
        }

        $t = self::tarjeta((string) $m->content);

        return $t === null ? null : $this->crearFila($m, $t, (int) $m->user_id, 'migrada');
    }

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
        $comprador = $de === 'cliente' ? $autor : (int) ChatParticipant::where('chat_id', $m->chat_id)
            ->where('role_id', app(RolesDelUsuario::class)->idEnLaV3(RolesDelUsuario::COMPRADOR))
            ->value('user_id');

        // Quien arma el pedido no lo confirma: si no, el cliente se pondría su propio precio.
        if ($accion === 'creada' && $de === 'cliente') {
            $t['status'] = self::PENDIENTE;
        }

        $fila = Preorden::create([
            'chat_id' => $m->chat_id,
            'message_id' => $m->id,
            'business_id' => Chat::whereKey($m->chat_id)->value('business_id'),
            'buyer_user_id' => $comprador ?: $autor,
            'created_by' => $autor,
            'origin' => $de,
            'status' => ($t['status'] ?? null) === self::CANCELADA ? 'cancelled' : 'pending',
            'is_adjusted' => (bool) ($t['ajustada'] ?? false),
            'confirmed_at' => ($t['status'] ?? null) === self::CONFIRMADA ? now() : null,
            'cancelled_at' => ($t['status'] ?? null) === self::CANCELADA ? now() : null,
        ]);
        $this->guardarLineas($fila, array_values($t['items'] ?? []), $accion === 'creada' ? $autor : null);
        $this->anotar($fila, $autor, $accion, null, ['status' => $fila->estado(), 'total' => $fila->total()]);

        return $fila;
    }

    // Nada se borra: lo que sigue se actualiza, lo nuevo se agrega y lo que falta queda quitado.
    /** @param  list<array<string, mixed>>  $items */
    private function guardarLineas(Preorden $fila, array $items, ?int $autor = null): void
    {
        $existen = DB::table('products')->whereIn('id', array_map(fn ($i) => (int) ($i['product_id'] ?? 0), $items))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $libres = $fila->lineas()->get()->keyBy('id');

        foreach (array_values($items) as $n => $i) {
            $id = (int) ($i['product_id'] ?? 0);
            $productoId = in_array($id, $existen, true) ? $id : null;
            $nombre = (string) ($i['name'] ?? 'Producto');
            $datos = ['product_id' => $productoId, 'product_name' => $nombre, 'position' => $n, ...self::lineaPactada($i)];
            // El mismo producto que ya estaba conserva su renglón; sin producto, se reconoce por el nombre.
            $suya = $libres->first(fn (LineaDePreorden $l) => $productoId !== null
                ? (int) $l->product_id === $productoId
                : $l->product_id === null && $l->product_name === $nombre);
            $datos += self::pesaje($i, $suya instanceof LineaDePreorden ? $suya : null, $autor);

            if ($suya instanceof LineaDePreorden) {
                $suya->fill($datos)->save();
                $libres->forget($suya->id);

                continue;
            }

            LineaDePreorden::create(['preorder_id' => $fila->id, ...$datos]);
        }

        if ($libres->isNotEmpty()) {
            LineaDePreorden::whereKey($libres->keys()->all())->update(['removed_at' => now(), 'removed_by' => $autor]);
        }

        $fila->unsetRelation('lineas');
    }

    // El `pesado` de la tarjeta lo escribe solo el servidor; sin él, la línea queda por pesar.
    /**
     * @param  array<string, mixed>  $i
     * @return array{weighed_qty: float|null, weighed_at: mixed, weighed_by: int|null}
     */
    private static function pesaje(array $i, ?LineaDePreorden $suya, ?int $autor): array
    {
        $pesado = is_array($i['pesado'] ?? null) ? round((float) ($i['pesado']['cantidad'] ?? 0), 3) : 0.0;

        if ($pesado <= 0) {
            return ['weighed_qty' => null, 'weighed_at' => null, 'weighed_by' => null];
        }

        // El mismo peso de antes conserva cuándo y quién lo pesó.
        if ($suya?->weighed_qty !== null && round((float) $suya->weighed_qty, 3) === $pesado) {
            return ['weighed_qty' => $pesado, 'weighed_at' => $suya->weighed_at, 'weighed_by' => $suya->weighed_by];
        }

        return ['weighed_qty' => $pesado, 'weighed_at' => now(), 'weighed_by' => $autor];
    }

    // La tarjeta (nombre, foto, cómo se pidió) con el precio de la tabla; al peso conserva sus toques.
    /**
     * @param  array<string, mixed>  $t
     * @return list<array<string, mixed>>
     */
    public function itemsDe(Preorden $fila, array $t): array
    {
        $lineas = $fila->lineas->values();

        return array_values(array_map(function (array $i, int $n) use ($lineas) {
            $linea = $lineas[$n] ?? null;

            if ($linea === null) {
                return $i;
            }

            return $linea->requested_by_unit === null
                ? [...$i, 'quantity' => self::numero($linea->quantity), 'price' => self::numero($linea->unit_price)]
                : [...$i, 'price' => self::numero($linea->unit_price)];
        }, array_values($t['items'] ?? []), array_keys(array_values($t['items'] ?? []))));
    }

    /** @param  array<string, mixed>  $t */
    private function copiarALaTarjeta(Message $m, Preorden $f, array $t, ?string $canceladaPor = null): void
    {
        $f->unsetRelation('lineas');
        $items = $this->itemsDe($f, $t);
        $cuenta = $this->cuentaDe($f);
        // `cancelada_por` y la cuenta los pone solo el servidor: el que manda la tarjeta no los trae escritos.
        unset($t['subtotal'], $t['descuento'], $t['cancelada_por'], $t['cuenta'], $t['order_id'], $t['cobro_en_curso']);
        // «Pagado» solo con la plata: con el QR abierto o caído la tarjeta sigue confirmada, por pagar.
        $sinPlata = $f->estado() === self::PAGADA && $this->cobroFallido($f->sale_id === null ? null : (int) $f->sale_id);
        $pagando = $sinPlata && DB::table('payments')->where('sale_id', $f->sale_id)->where('status', 'pending')->exists();
        $m->content = (string) json_encode([
            ...$t,
            'preorden_id' => $f->id,
            'status' => $sinPlata ? self::CONFIRMADA : $f->estado(),
            'items' => $items,
            // `subtotal`, `descuento` y `total` (de productos) los lee la app de antes; `cuenta` trae el resto.
            ...($cuenta['descuento'] > 0 ? ['subtotal' => $cuenta['subtotal'], 'descuento' => $cuenta['descuento']] : []),
            'total' => $cuenta['total_productos'],
            'cuenta' => $cuenta,
            'ajustada' => $f->is_adjusted,
            ...($f->sale_id ? ['order_id' => $f->sale_id] : []),
            ...($canceladaPor !== null ? ['cancelada_por' => $canceladaPor] : []),
            ...($pagando ? ['cobro_en_curso' => true] : []),
        ]);
        $m->save();
    }

    // Decisión del dueño (2026-12-20): la tarjeta enseña lo que se cobrará, con la cuenta del pago.
    /** @return array<string, mixed> */
    private function cuentaDe(Preorden $f): array
    {
        return ($f->sale_id !== null ? $this->cuenta->delPedido((int) $f->sale_id) : null)
            ?? $this->cuenta->paraLaTarjeta($f);
    }

    // Decisión del dueño (2026-12-29): confirmada y sin pagar en una hora se anula; la tarjeta queda.
    public function vencer(Message $m): bool
    {
        $fila = $this->fila($m, true);
        $t = self::tarjeta((string) $m->content);

        $venta = $fila?->sale_id === null ? null : (int) $fila->sale_id;
        // También la «pagada» con el QR o enlace sin cobrar: sin plata es una confirmada por pagar.
        $porPagar = $fila !== null && ($fila->estado() === self::CONFIRMADA
            || ($fila->estado() === self::PAGADA && $this->cobroFallido($venta)));

        if ($fila === null || $t === null || ! $porPagar) {
            return false;
        }

        // Un cobro abierto se respeta: el barrido de cobros lo cierra y la próxima pasada la anula.
        if ($fila->sale_id !== null && DB::table('payments')->where('sale_id', $fila->sale_id)->where('status', 'pending')->exists()) {
            return false;
        }

        if ($fila->sale_id !== null) {
            $this->soltarIntentoAnterior((int) $fila->sale_id);
        }

        $antes = ['status' => $fila->estado(), 'total' => $fila->total()];
        $fila->fill(['sale_id' => null, 'status' => 'cancelled', 'cancelled_at' => now()])->save();
        $this->anotar($fila, null, 'vencida', $antes, ['status' => $fila->estado(), 'total' => $fila->total()]);
        $this->copiarALaTarjeta($m, $fila, $t, 'vencida');

        return true;
    }

    // Decisión del dueño (2026-12-29): pendiente sin respuesta en 2 horas se anula; la tarjeta queda.
    public function vencerSinRespuesta(Message $m): bool
    {
        $fila = $this->fila($m, true);
        $t = self::tarjeta((string) $m->content);

        if ($fila === null || $t === null || $fila->estado() !== self::PENDIENTE) {
            return false;
        }

        $antes = ['status' => $fila->estado(), 'total' => $fila->total()];
        $fila->fill(['status' => 'cancelled', 'cancelled_at' => now()])->save();
        $this->anotar($fila, null, 'sin_respuesta', $antes, ['status' => $fila->estado(), 'total' => $fila->total()]);
        $this->copiarALaTarjeta($m, $fila, $t, 'sin_respuesta');

        return true;
    }

    // Vuelve a cotizar la tarjeta sin cambiar su estado: la usa el cobro cuando el total cambió.
    public function recotizar(Message $m): void
    {
        $fila = $this->fila($m, true);
        $t = self::tarjeta((string) $m->content);

        if ($fila !== null && $t !== null) {
            $this->copiarALaTarjeta($m, $fila, $t, $t['cancelada_por'] ?? null);
        }
    }

    /**
     * @param  array<string, mixed>|null  $antes
     * @param  array<string, mixed>|null  $despues
     */
    private function anotar(Preorden $f, ?int $quien, string $accion, ?array $antes, ?array $despues): void
    {
        PreordenEvento::create([
            'preorder_id' => $f->id, 'user_id' => $quien, 'action' => $accion, 'before_data' => $antes, 'after_data' => $despues,
        ]);
    }

    // Guarda la respuesta ya validada por `responder`; si cambió lo pedido, devuelve el aviso.
    /** @param  array<string, mixed>  $nueva */
    public function aplicar(Message $m, array $nueva, int $yo): ?Message
    {
        $fila = $this->fila($m, true);

        if ($fila === null) {
            return null;
        }

        $t = self::tarjeta((string) $m->content) ?? [];
        $antes = ['status' => $fila->estado(), 'items' => $this->itemsDe($fila, $t), 'total' => $fila->total()];

        if (isset($nueva['cambio_del_cliente']) && $nueva['status'] === self::PENDIENTE && $yo === (int) $fila->buyer_user_id) {
            return $this->aplicarElCambio($m, $fila, $nueva, $yo, [...$antes, 'origin' => $fila->origin]);
        }

        // Lo que cambió el cliente se marca solo hasta que alguien conteste la tarjeta.
        unset($nueva['cambio_del_cliente']);
        $confirmada = $nueva['status'] === self::CONFIRMADA;
        // La que armó la tienda y ella misma cambió: sigue viva, esperando que el cliente la apruebe.
        $sigue = $confirmada || $nueva['status'] === self::PENDIENTE;
        // El «Antes» del resumen es la cuenta de la tarjeta sin ajustar, con promociones y al 100.
        $totalAntes = $sigue && ($nueva['ajustada'] ?? false) ? (float) $this->cuentaDe($fila)['total_productos'] : 0.0;

        if (isset($nueva['items'])) {
            $this->guardarLineas($fila, array_values($nueva['items']), $yo);
        }

        // Reajustada tras un cobro fallido: esa venta escondida se anula y el cliente paga la nueva.
        $reajusteConVenta = $confirmada && $fila->sale_id !== null;
        if ($reajusteConVenta) {
            $this->soltarIntentoAnterior((int) $fila->sale_id);
        }

        $fila->fill([
            ...($reajusteConVenta ? ['sale_id' => null] : []),
            'status' => $sigue ? 'pending' : 'cancelled',
            'is_adjusted' => (bool) ($nueva['ajustada'] ?? $fila->is_adjusted),
            'confirmed_at' => $confirmada ? now() : $fila->confirmed_at,
            'cancelled_at' => $sigue ? $fila->cancelled_at : now(),
        ])->save();

        $accion = $sigue ? ($fila->is_adjusted ? 'ajustada' : 'confirmada') : 'cancelada';
        $this->anotar($fila, $yo, $accion, $antes, ['status' => $fila->estado(), 'items' => $this->itemsDe($fila, $nueva), 'total' => $fila->total()]);
        // Sin esto el vecino que la retiraba leía «El negocio no pudo atenderlo».
        $quien = $yo === (int) $fila->buyer_user_id ? 'cliente' : 'negocio';
        $this->copiarALaTarjeta($m, $fila, $nueva, $sigue ? null : $quien);

        // La tienda anuló lo que el cliente ya tenía para contestar o pagar: se le dice, con push.
        if (! $sigue && $quien === 'negocio' && ($antes['status'] === self::CONFIRMADA || self::deQuien($t) === 'negocio')) {
            return $this->avisarQueLaTiendaAnulo($m, $fila, $yo);
        }

        return $sigue && $fila->is_adjusted ? $this->avisarDelAjuste($m, $fila, $antes['items'], $totalAntes, $yo) : null;
    }

    public const AVISO_ANULADA_POR_LA_TIENDA = 'Anulamos este pedido. Si aún lo quieres, escríbenos y te lo armamos de nuevo.';

    private function avisarQueLaTiendaAnulo(Message $m, Preorden $fila, int $yo): Message
    {
        $aviso = Message::create([
            'chat_id' => $m->chat_id,
            'user_id' => $yo,
            'role_id' => User::find($yo)?->rol,
            'content' => self::AVISO_ANULADA_POR_LA_TIENDA,
            'created_at' => now(),
        ]);
        $this->anotar($fila, $yo, 'aviso_de_anulacion', null, ['message_id' => $aviso->id]);

        return $aviso;
    }

    // Vuelve a la tienda sin confirmar: el cliente no paga hasta que ella revise lo que cambió.
    /**
     * @param  array<string, mixed>  $nueva
     * @param  array<string, mixed>  $antes
     */
    private function aplicarElCambio(Message $m, Preorden $fila, array $nueva, int $yo, array $antes): Message
    {
        $this->guardarLineas($fila, array_values($nueva['items']), $yo);

        // El cobro que falló se anula: el cliente pagará lo que la tienda confirme ahora.
        if ($fila->sale_id !== null) {
            $this->soltarIntentoAnterior((int) $fila->sale_id);
        }

        $fila->fill(['sale_id' => null, 'status' => 'pending', 'origin' => 'cliente', 'is_adjusted' => false, 'confirmed_at' => null])->save();
        $cambio = $nueva['cambio_del_cliente'];
        unset($cambio['base']);
        $this->anotar($fila, $yo, 'cambio_del_cliente', $antes,
            ['status' => $fila->estado(), 'items' => $this->itemsDe($fila, $nueva), 'total' => $fila->total(), 'cambio' => $cambio]);
        $this->copiarALaTarjeta($m, $fila, $nueva);

        // Como cualquier mensaje del chat: la tienda lo lee en vivo y le llega el push de siempre.
        $aviso = Message::create([
            'chat_id' => $m->chat_id,
            'user_id' => $yo,
            'role_id' => User::find($yo)?->rol,
            'content' => (string) $cambio['texto'],
            'created_at' => now(),
        ]);
        $this->anotar($fila, $yo, 'aviso_de_cambio', null, ['message_id' => $aviso->id]);

        return $aviso;
    }

    // El cliente valida: le llega por escrito qué cambió y por qué, y la app de hoy lo pinta.
    /** @param  list<array<string, mixed>>  $antes */
    private function avisarDelAjuste(Message $m, Preorden $fila, array $antes, float $totalAntes, int $yo): ?Message
    {
        $tarjeta = self::tarjeta((string) $m->content) ?? [];
        $firma = md5((string) json_encode($tarjeta['items'] ?? []));
        $ultimo = PreordenEvento::where('preorder_id', $fila->id)->where('action', 'aviso_de_ajuste')->orderByDesc('id')->first();

        // Uno por ajuste: la misma versión de la tarjeta no se avisa dos veces; un reajuste, sí.
        if (($ultimo?->after_data['firma'] ?? null) === $firma) {
            return null;
        }

        $texto = self::resumenDelAjuste($antes, $tarjeta['items'] ?? [], $totalAntes, (float) ($tarjeta['cuenta']['total_productos'] ?? 0));

        if ($texto === null) {
            return null;
        }

        $aviso = Message::create([
            'chat_id' => $m->chat_id,
            'user_id' => $yo,
            'role_id' => User::find($yo)?->rol,
            'content' => $texto,
            'created_at' => now(),
        ]);
        $this->anotar($fila, $yo, 'aviso_de_ajuste', null, ['message_id' => $aviso->id, 'firma' => $firma]);

        return $aviso;
    }

    /**
     * @param  array<int, array<string, mixed>>  $antes
     * @param  array<int, array<string, mixed>>  $despues
     */
    public static function resumenDelAjuste(array $antes, array $despues, float $totalAntes, float $totalAhora): ?string
    {
        $quedan = collect($despues)->keyBy(fn ($i) => (int) ($i['product_id'] ?? 0));
        $reemplazos = collect($despues)->filter(fn ($i) => isset($i['reemplaza']))->keyBy(fn ($i) => (int) $i['reemplaza']);
        $lineas = [];
        $pesadas = [];

        foreach ($antes as $i) {
            $id = (int) ($i['product_id'] ?? 0);
            $nombre = (string) ($i['name'] ?? 'Producto');
            $nueva = $reemplazos->get($id);
            $sigue = $nueva === null ? $quedan->get($id) : null;

            if ($nueva !== null) {
                $lineas[] = Texto::tachado(self::conImporte($i)).' → '.self::conImporte($nueva);
            } elseif ($sigue === null) {
                $lineas[] = Texto::tachado($nombre).' — no lo tenemos';
            } else {
                // Lo pesado ahora se dice aparte, con el peso real y lo que había pedido.
                $pesoNuevo = is_array($sigue['pesado'] ?? null) && ($sigue['pesado'] ?? null) != ($i['pesado'] ?? null);
                $deMas = $pesoNuevo ? self::pesadaDistinta($i, $sigue) : null;
                if ($deMas !== null) {
                    $pesadas[] = $deMas;
                }
                $cambios = array_filter([
                    ! $pesoNuevo && (float) $sigue['quantity'] !== (float) $i['quantity'] ? self::numero($i['quantity']).' → '.self::numero($sigue['quantity']) : null,
                    // Al peso cambia lo pedido (peso o plata): se dice con lo que se cobra.
                    ! $pesoNuevo && isset($i['pedido_por']) && round(self::importe($sigue), 2) !== round(self::importe($i), 2)
                        ? Pesos::texto(Pesos::alCien(self::importe($i))).' → '.Pesos::texto(Pesos::alCien(self::importe($sigue))) : null,
                    // Al 100, como se cobra: «$1.150 c/u» se cobraba $1.200.
                    Pesos::alCien((float) $sigue['price']) !== Pesos::alCien((float) $i['price'])
                        ? Pesos::texto(Pesos::alCien((float) $i['price'])).' → '.Pesos::texto(Pesos::alCien((float) $sigue['price'])).' c/u' : null,
                ]);
                if ($cambios !== []) {
                    $lineas[] = $nombre.': '.implode(', ', $cambios);
                }
            }
        }

        foreach ($despues as $i) {
            if (($i['agrega'] ?? false) === true && ! collect($antes)->contains(fn ($a) => (int) ($a['product_id'] ?? 0) === (int) $i['product_id'])) {
                $lineas[] = 'Se agregó: '.self::conImporte($i);
            }
        }

        if ($lineas === [] && $pesadas === []) {
            return null;
        }

        return implode("\n", [
            ...($lineas !== [] ? ['Cambiamos tu pedido:', ...$lineas] : []),
            ...($pesadas !== [] ? ['Pesamos tu pedido:', ...$pesadas] : []),
            'Antes '.Pesos::texto($totalAntes).' · Ahora '.Pesos::texto($totalAhora),
            'Si estás de acuerdo, toca «Ir a pagar». Si no, «Ya no lo quiero».',
            'Si prefieres otra cosa, escríbenos aquí y lo cambiamos.',
        ]);
    }

    // «Pechuga 0,6 libras · $7.200 (pediste $6.000)»; si al 100 da lo mismo, no hay nada que avisar.
    /**
     * @param  array<string, mixed>  $antes
     * @param  array<string, mixed>  $ahora
     */
    private static function pesadaDistinta(array $antes, array $ahora): ?string
    {
        $pedido = Pesos::alCien(self::importe($antes));
        $cobra = Pesos::alCien(self::importe($ahora));

        if ($pedido === $cobra) {
            return null;
        }

        $peso = UnidadDeVenta::enPalabras((float) $ahora['pesado']['cantidad'], (string) ($ahora['pesado']['unidad'] ?? ''));

        return ($ahora['name'] ?? 'Producto').' '.$peso.' · '.Pesos::texto($cobra).' (pediste '.Pesos::texto($pedido).')';
    }

    // El importe de la línea al 100, como `LineaDePreorden::importe`; la cantidad solo si pasa de uno.
    /** @param  array<string, mixed>  $i */
    private static function conImporte(array $i): string
    {
        $precio = (float) ($i['price'] ?? 0);
        $como = $i['pedido_por'] ?? null;
        $importe = match (true) {
            $como === 'valor' => Pesos::alCien((float) ($i['requested_value'] ?? 0)),
            $como === 'cantidad' && isset($i['requested_qty']) => Pesos::alCien($precio * (float) $i['requested_qty']),
            default => Pesos::linea($precio, (float) ($i['quantity'] ?? 0)),
        };
        $veces = $como === null && (float) ($i['quantity'] ?? 1) > 1 ? ' ×'.self::numero($i['quantity']) : '';

        return ($i['name'] ?? 'Producto').$veces.' ('.Pesos::texto($importe).')';
    }

    /** @param  array<string, mixed>  $t */
    public function puedeMandar(User $quien, ?int $negocioId, array $t): bool
    {
        if ($negocioId === null) {
            return false;
        }

        return self::deQuien($t) === 'cliente'
            ? (int) $quien->rol === 1
            : $this->negocios->administra((int) $quien->getKey(), $negocioId);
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

        $antes = [...$antes, 'items' => $this->itemsDe($fila, $antes)];
        $estado = $despues['status'] ?? null;

        // El comprador manda su tarjeta «pendiente» solo para cambiarla: vuelve a la tienda.
        if ($estado === self::PENDIENTE && (int) $fila->buyer_user_id === $yo
            && ! $this->negocios->administra($yo, (int) $fila->business_id)) {
            return app(CambioDelCliente::class)->cambiar($fila, $yo, $antes, $despues);
        }

        if ($fila->estado() !== self::PENDIENTE) {
            if ($this->retiraLaConfirmada($fila, $yo, $antes, $despues) || $this->laTiendaAnula($fila, $yo, $antes, $despues)) {
                return [...$antes, 'status' => self::CANCELADA];
            }

            return $this->reajuste($fila, $yo, $antes, $despues) ?? 'cerrada';
        }

        $negocioId = Chat::whereKey($m->chat_id)->value('business_id');
        $esDelNegocio = $negocioId !== null && $this->negocios->administra($yo, (int) $negocioId);

        // La tienda cambia la que ella armó mientras el cliente no la contesta: sigue pendiente de él.
        if ($estado === self::PENDIENTE && $esDelNegocio && self::deQuien($antes) === 'negocio') {
            return $this->cambiarLaPropia($antes, $despues, (int) $negocioId);
        }

        if (! in_array($estado, [self::CONFIRMADA, self::CANCELADA], true)) {
            return 'estado_invalido';
        }

        // La armó el negocio: el cliente la contesta tal cual; la tienda solo la anula, si se equivocó.
        if (self::deQuien($antes) === 'negocio') {
            $anula = $esDelNegocio && $estado === self::CANCELADA;

            return ($esDelNegocio && ! $anula) || ! $this->igualSinEstado($antes, $despues) ? 'no_permitido' : [...$antes, 'status' => $estado];
        }

        // Del cliente: la retira el comprador, aunque la escribiera la tienda; el negocio la contesta.
        if ((int) $fila->buyer_user_id === $yo && ! $esDelNegocio) {
            return $estado === self::CANCELADA && $this->igualSinEstado($antes, $despues)
                ? [...$antes, 'status' => $estado]
                : 'no_permitido';
        }

        if (! $esDelNegocio) {
            return 'no_permitido';
        }

        $mandadas = $despues['items'] ?? $antes['items'] ?? [];
        $items = $this->ajustar($antes['items'] ?? [], $mandadas, (int) $negocioId);

        if (is_string($items)) {
            return $items;
        }

        // Al cancelar no se pesa nada; al confirmar, lo al peso va pesado.
        if ($estado === self::CONFIRMADA) {
            $items = $this->pesaje->pesar($items, array_values($mandadas), $antes['items'] ?? [], (int) $negocioId, true);
        }

        return [
            ...$antes,
            'status' => $estado,
            'items' => $items,
            'total' => self::total($items),
            // Pesar y que dé lo mismo no es un ajuste: el cliente paga lo que pidió.
            'ajustada' => self::sinPesado($items) != self::sinPesado($antes['items'] ?? []),
        ];
    }

    /**
     * @param  array<string, mixed>  $antes
     * @param  array<string, mixed>  $despues
     * @return array<string, mixed>|string
     */
    private function cambiarLaPropia(array $antes, array $despues, int $negocioId): array|string
    {
        $mandadas = $despues['items'] ?? $antes['items'] ?? [];
        $items = $this->ajustar($antes['items'] ?? [], $mandadas, $negocioId);

        if (is_string($items)) {
            return $items;
        }

        $items = $this->pesaje->pesar($items, array_values($mandadas), $antes['items'] ?? [], $negocioId, false);

        if (! $this->cambiaLaTarjeta($antes['items'] ?? [], $items)) {
            return 'cerrada';
        }

        return [...$antes, 'status' => self::PENDIENTE, 'items' => $items, 'total' => self::total($items), 'ajustada' => true];
    }

    // Mientras el cliente no pague, el negocio la puede volver a cambiar: el cliente pidió otra cosa.
    /**
     * @param  array<string, mixed>  $antes
     * @param  array<string, mixed>  $despues
     * @return array<string, mixed>|string|null null si no es un reajuste del negocio.
     */
    private function reajuste(Preorden $fila, int $yo, array $antes, array $despues): array|string|null
    {
        $negocioId = (int) $fila->business_id;

        if (($despues['status'] ?? null) !== self::CONFIRMADA
            || ! in_array($fila->estado(), [self::CONFIRMADA, self::PAGADA], true)
            || ! $this->negocios->administra($yo, $negocioId)) {
            return null;
        }

        $venta = $fila->sale_id === null ? null : (int) $fila->sale_id;

        if ($fila->estado() === self::PAGADA && ! $this->cobroFallido($venta)) {
            return 'preorden_pagada';
        }

        // Con el QR o el enlace abiertos, cambiar el total dejaría al cliente pagando otra cosa.
        if ($venta !== null && DB::table('payments')->where('sale_id', $venta)->where('status', 'pending')->exists()) {
            return 'cobro_en_curso';
        }

        $mandadas = $despues['items'] ?? $antes['items'] ?? [];
        $items = $this->ajustar($antes['items'] ?? [], $mandadas, $negocioId);

        if (is_string($items)) {
            return $items;
        }

        $items = $this->pesaje->pesar($items, array_values($mandadas), $antes['items'] ?? [], $negocioId, true);

        // La misma tarjeta otra vez no es un reajuste: no cambia nada ni le llega otro mensaje.
        if (! $this->cambiaLaTarjeta($antes['items'] ?? [], $items)) {
            return 'cerrada';
        }

        return [...$antes, 'status' => self::CONFIRMADA, 'items' => $items, 'total' => self::total($items), 'ajustada' => true];
    }

    /**
     * @param  array<int, array<string, mixed>>  $antes
     * @param  array<int, array<string, mixed>>  $despues
     */
    private function cambiaLaTarjeta(array $antes, array $despues): bool
    {
        return ! $this->igualSinEstado(['items' => $antes], ['items' => $despues], true);
    }

    // Confirmada y sin pagar se quedaba para siempre si el pago fallaba: el comprador la puede retirar.
    /**
     * @param  array<string, mixed>  $antes
     * @param  array<string, mixed>  $despues
     */
    private function retiraLaConfirmada(Preorden $fila, int $yo, array $antes, array $despues): bool
    {
        if ($fila->estado() !== self::CONFIRMADA || ($despues['status'] ?? null) !== self::CANCELADA) {
            return false;
        }

        $esDelNegocio = $this->negocios->administra($yo, (int) $fila->business_id);

        return ! $esDelNegocio && (int) $fila->buyer_user_id === $yo && $this->igualSinEstado($antes, $despues);
    }

    // Decisión del dueño (2026-12-30): la tienda anula la confirmada sin pagar si se equivocó en algo.
    /**
     * @param  array<string, mixed>  $antes
     * @param  array<string, mixed>  $despues
     */
    private function laTiendaAnula(Preorden $fila, int $yo, array $antes, array $despues): bool
    {
        return $fila->estado() === self::CONFIRMADA && ($despues['status'] ?? null) === self::CANCELADA
            && $this->negocios->administra($yo, (int) $fila->business_id) && $this->igualSinEstado($antes, $despues);
    }

    // Bajar, subir, quitar o corregir precio; una línea nueva reemplaza otra o viene con `agrega`.
    /**
     * @param  array<int, array<string, mixed>>  $antes
     * @param  array<int, array<string, mixed>>  $despues
     * @return list<array<string, mixed>>|string
     */
    private function ajustar(array $antes, array $despues, int $negocioId): array|string
    {
        $pedidas = collect($antes)->keyBy(fn ($i) => (int) ($i['product_id'] ?? 0));
        $siguen = array_map(fn ($i) => (int) ($i['product_id'] ?? 0), $despues);
        $reemplazadas = [];
        $agregadas = [];
        $quedan = [];

        foreach ($despues as $i) {
            $original = $pedidas->get((int) ($i['product_id'] ?? 0));

            if ($original === null && ($i['agrega'] ?? false) === true) {
                $nueva = $this->agregado($i, $agregadas, $negocioId);

                if (is_string($nueva)) {
                    return $nueva;
                }

                $agregadas[] = (int) $nueva['product_id'];
                $quedan[] = $nueva;

                continue;
            }

            if ($original === null) {
                $nueva = $this->reemplazo($i, $pedidas, $siguen, $reemplazadas, $negocioId);

                if (is_string($nueva)) {
                    return $nueva;
                }

                $reemplazadas[] = (int) $nueva['reemplaza'];
                $quedan[] = $nueva;

                continue;
            }

            $cantidad = (float) ($i['quantity'] ?? 0);

            // Subir también vale: el cliente lo vuelve a aprobar antes de pagar.
            if ($cantidad <= 0 || $cantidad > self::MAXIMO_POR_LINEA) {
                return 'cantidad_invalida';
            }

            $precio = (float) ($i['price'] ?? 0);
            $aMano = round($precio, 2) !== round((float) ($original['price'] ?? 0), 2);

            // Mínimo $100 a mano: por debajo de $50 el redondeo al 100 lo dejaba en $0.
            if ($precio <= 0 || ($aMano && $precio < 100)) {
                return 'precio_invalido';
            }

            $pesado = $this->pesoPedido($original, $i);

            if (is_string($pesado)) {
                return $pesado;
            }

            $quedan[] = [...$original, ...$pesado, 'quantity' => $i['quantity'], 'price' => $precio];
        }

        if ($quedan === []) {
            return 'sin_productos';
        }

        $this->sinAgotados($negocioId, $quedan, $pedidas);

        return $quedan;
    }

    // Con inventario, lo que la tienda agrega o sube no pasa de lo que hay; bajar siempre se puede.
    /**
     * @param  list<array<string, mixed>>  $quedan
     * @param  Collection<int, array<string, mixed>>  $pedidas
     */
    public function sinAgotados(int $negocioId, array $quedan, Collection $pedidas): void
    {
        $suben = array_values(array_filter($quedan, function (array $l) use ($pedidas) {
            $antes = $pedidas->get((int) ($l['product_id'] ?? 0));

            return $antes === null
                || (float) ($l['quantity'] ?? 0) > (float) ($antes['quantity'] ?? 0)
                || (float) ($l['requested_qty'] ?? 0) > (float) ($antes['requested_qty'] ?? 0);
        }));

        if ($suben !== [] && ($falta = $this->inventario->faltante($negocioId, $suben)) !== null) {
            throw new ProductoAgotado($falta);
        }
    }

    // «Armarle el pedido» mandaba el queso como 1 × $35.000: al peso sin cómo, la plata es lo pactado.
    /**
     * @param  array<string, mixed>  $t
     * @return array<string, mixed>|string La tarjeta completa, o qué le falta para el tendero.
     */
    public function conComoSePidio(int $negocioId, array $t): array|string
    {
        $items = array_values($t['items'] ?? []);
        $sinComo = array_values(array_filter($items, fn ($i) => is_array($i) && ! isset($i['pedido_por'])));

        if ($sinComo === []) {
            return $t;
        }

        [$precios, , $surtido] = $this->economia->preciosDelServidor(
            array_map(fn ($i) => ['product_id' => (int) ($i['product_id'] ?? 0)], $sinComo), $negocioId);
        $cambio = false;

        foreach ($items as $n => $i) {
            $id = (int) ($i['product_id'] ?? 0);

            if (isset($i['pedido_por']) || ! $precios->has($id) || ! UnidadDeVenta::esPeso($surtido[$id]->sale_unit)) {
                continue;
            }

            $plata = Pesos::linea((float) ($i['price'] ?? 0), (float) ($i['quantity'] ?? 0));

            if ($plata <= 0) {
                return 'Di cuánto lleva de '.($i['name'] ?? 'ese producto').': el peso o la plata.';
            }

            // El precio del catálogo y la plata: el peso a despachar es la plata entre ese precio.
            $items[$n] = [...$i, 'quantity' => 1, 'price' => self::numero($precios[$id]),
                'sale_unit' => $surtido[$id]->sale_unit, 'pedido_por' => 'valor', 'requested_value' => $plata];
            $cambio = true;
        }

        return $cambio ? [...$t, 'items' => $items, 'total' => self::total($items)] : $t;
    }

    // La tarjeta nueva del cliente (o de la tienda) tampoco puede llevar lo agotado.
    /** @param  array<string, mixed>  $t */
    public function agotadoAlMandar(int $negocioId, array $t): ?string
    {
        return $this->inventario->faltante($negocioId, array_values($t['items'] ?? []))['message'] ?? null;
    }

    // Al peso se cambia el peso o la plata pedida, no los toques: es lo que se cobra.
    /**
     * @param  array<string, mixed>  $original
     * @param  array<string, mixed>  $i
     * @return array<string, mixed>|string
     */
    private function pesoPedido(array $original, array $i): array|string
    {
        $campo = match ($original['pedido_por'] ?? null) {
            'valor' => 'requested_value',
            'cantidad' => 'requested_qty',
            default => null,
        };

        if ($campo === null || ! isset($i[$campo])) {
            return [];
        }

        $valor = (float) $i[$campo];

        return $valor > 0 && $valor <= ($campo === 'requested_value' ? 10_000_000 : 1000) ? [$campo => self::numero($valor)] : 'cantidad_invalida';
    }

    // Un producto que el cliente no pidió: activo en la tienda, con el precio de lista y su promoción.
    /**
     * @param  array<string, mixed>  $i
     * @param  list<int>  $hechas
     * @return array<string, mixed>|string
     */
    public function agregado(array $i, array $hechas, int $negocioId): array|string
    {
        $id = (int) ($i['product_id'] ?? 0);

        if (in_array($id, $hechas, true)) {
            return 'agregado_repetido';
        }

        // El mismo filtro del cobro: de esta tienda, activo y con precio; si no, no se podría pagar.
        [$precios, , $surtido] = $this->economia->preciosDelServidor([['product_id' => $id]], $negocioId);

        if (! $precios->has($id)) {
            return 'agregado_no_disponible';
        }

        $oferta = $surtido[$id];
        $lista = self::numero($precios[$id]);

        // El precio es el del catálogo: la promoción y el redondeo al 100 los pone `CuentaDeLaPreorden`.
        if (isset($i['price']) && round((float) $i['price'], 2) !== round((float) $lista, 2)) {
            return 'agregado_otro_precio';
        }

        $linea = ['product_id' => $id, 'name' => (string) ($oferta->product->name ?? 'Producto'),
            'image' => $oferta->product->image ?? null, 'price' => $lista, 'agrega' => true];
        $como = $i['pedido_por'] ?? null;

        if (UnidadDeVenta::esPeso($oferta->sale_unit)) {
            $campo = $como === 'valor' ? 'requested_value' : 'requested_qty';
            $peso = $this->pesoPedido(['pedido_por' => $como === 'valor' ? 'valor' : 'cantidad'], $i);

            if (is_string($peso) || ! isset($peso[$campo])) {
                return 'cantidad_invalida';
            }

            // Con su medida, como al crearla: sin ella la app no sabe si son libras o kilos.
            $linea += ['quantity' => 1, 'sale_unit' => $oferta->sale_unit, 'pedido_por' => $como === 'valor' ? 'valor' : 'cantidad', ...$peso];
        } else {
            $cantidad = (float) ($i['quantity'] ?? 0);

            if ($cantidad < 1 || $cantidad > self::MAXIMO_POR_LINEA || floor($cantidad) !== $cantidad) {
                return 'cantidad_invalida';
            }

            $linea['quantity'] = (int) $cantidad;
        }

        return $this->economia->lineasQueNoSePuedenPedirAsi([$linea], $surtido) === null ? $linea : 'agregado_otra_unidad';
    }

    // Lo que pidió el cliente, con otro producto: la tienda puede cambiar cantidad, peso o precio.
    /**
     * @param  array<string, mixed>  $i
     * @param  Collection<int, array<string, mixed>>  $pedidas
     * @param  list<int>  $siguen
     * @param  list<int>  $hechas
     * @return array<string, mixed>|string
     */
    private function reemplazo(array $i, Collection $pedidas, array $siguen, array $hechas, int $negocioId): array|string
    {
        if (! isset($i['reemplaza'])) {
            return 'producto_no_pedido';
        }

        $de = (int) $i['reemplaza'];
        $original = $pedidas->get($de);

        // Agregar sin quitar sería cobrarle algo que no pidió; dos reemplazos de uno, también.
        if ($original === null || in_array($de, $siguen, true) || in_array($de, $hechas, true)) {
            return 'reemplazo_invalido';
        }

        $id = (int) ($i['product_id'] ?? 0);
        // El mismo filtro del cobro: de esta tienda, activo y con precio; si no, no se podría pagar.
        [$precios, , $surtido] = $this->economia->preciosDelServidor([['product_id' => $id]], $negocioId);

        if (! $precios->has($id)) {
            return 'reemplazo_no_disponible';
        }

        $nueva = $surtido[$id];
        $delOriginal = ProductBusiness::where('business_id', $negocioId)->where('product_id', $de)->first();
        $unidad = $delOriginal->sale_unit ?? UnidadDeVenta::UNIDAD;
        $alPeso = UnidadDeVenta::esPeso($unidad) || isset($original['pedido_por']);

        // Al peso el peso pedido está en la unidad del producto: 1 kg no se vuelve 1 libra.
        if ($alPeso ? $nueva->sale_unit !== $unidad : UnidadDeVenta::esPeso($nueva->sale_unit)) {
            return 'reemplazo_otra_unidad';
        }

        $lista = (float) $precios[$id];
        // Sin precio viene el de lista; a mano, con el mismo mínimo que una línea ajustada.
        $precio = isset($i['price']) ? (float) $i['price'] : $lista;

        if ($precio <= 0 || (round($precio, 2) !== round($lista, 2) && $precio < 100)) {
            return 'precio_invalido';
        }

        $cuanto = $this->cuantoLleva($original, $i);

        if (is_string($cuanto)) {
            return $cuanto;
        }

        // La promoción y el redondeo al 100 los pone `CuentaDeLaPreorden`.
        $linea = [
            ...$original,
            ...$cuanto,
            'product_id' => $id,
            'name' => (string) ($nueva->product->name ?? 'Producto'),
            'image' => $nueva->product->image ?? null,
            'price' => self::numero($precio),
            'reemplaza' => $de,
        ];

        return $this->economia->lineasQueNoSePuedenPedirAsi([$linea], $surtido) === null ? $linea : 'reemplazo_otra_unidad';
    }

    // Del reemplazo: unidades enteras hasta el tope, o el peso o la plata si es al peso.
    /**
     * @param  array<string, mixed>  $original
     * @param  array<string, mixed>  $i
     * @return array<string, mixed>|string
     */
    private function cuantoLleva(array $original, array $i): array|string
    {
        if (isset($original['pedido_por'])) {
            return $this->pesoPedido($original, $i);
        }

        if (! isset($i['quantity'])) {
            return [];
        }

        $cantidad = (float) $i['quantity'];

        if ($cantidad < 1 || $cantidad > self::MAXIMO_POR_LINEA || floor($cantidad) !== $cantidad) {
            return 'cantidad_invalida';
        }

        return ['quantity' => (int) $cantidad];
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function igualSinEstado(array $a, array $b, bool $conLoPedido = false): bool
    {
        // Para la tienda cuenta lo pedido y lo pesado; el cliente que contesta tal cual sigue como antes.
        $lineas = fn (array $c) => collect($c['items'] ?? [])
            ->map(fn ($i) => [
                (int) ($i['product_id'] ?? 0), (float) ($i['quantity'] ?? 0), (float) ($i['price'] ?? 0),
                ...($conLoPedido ? [
                    round((float) ($i['requested_qty'] ?? 0), 3), round((float) ($i['requested_value'] ?? 0), 2),
                    is_array($i['pesado'] ?? null) ? [(float) ($i['pesado']['kg'] ?? 0), (float) ($i['pesado']['cantidad'] ?? 0)] : [],
                ] : []),
            ])
            ->sort()->values()->all();

        return $lineas($a) === $lineas($b);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private static function sinPesado(array $items): array
    {
        return array_values(array_map(function ($i) {
            unset($i['pesado']);

            return $i;
        }, $items));
    }

    /**
     * @param  list<array<string, mixed>>  $productos
     * @return array{0: Message, 1: array<string, mixed>, 2: Preorden}|string
     */
    public function paraPagar(int $messageId, int $compradorId, int $negocioId, array $productos): array|string
    {
        $m = Message::whereKey($messageId)->lockForUpdate()->first();
        $t = $m ? self::tarjeta((string) $m->content) : null;

        if ($m === null || $t === null) {
            return 'preorden_ajena';
        }

        $chat = Chat::whereKey($m->chat_id)->first();
        $esSuya = $chat && (int) $chat->business_id === $negocioId
            && ChatParticipant::where('chat_id', $chat->id)->where('user_id', $compradorId)->exists();
        $fila = $esSuya ? $this->fila($m, true) : null;

        if ($fila === null) {
            return 'preorden_ajena';
        }

        $t = [...$t, 'items' => $this->itemsDe($fila, $t)];

        // Una preorden pagada ya tiene su venta, salvo que su cobro en línea fallara y siga escondida.
        if ($fila->estado() === self::PAGADA && ! $this->cobroFallido($fila->sale_id === null ? null : (int) $fila->sale_id)) {
            return 'preorden_pagada';
        }

        if (! in_array($fila->estado(), [self::CONFIRMADA, self::PAGADA], true)) {
            return 'preorden_sin_confirmar';
        }

        if (! $this->esLoPactado(collect($t['items']), collect($productos), $this->pactadoPorProducto($fila, $t))) {
            return 'preorden_distinta';
        }

        return [$m, $t, $fila];
    }

    // Lo que vale cada producto según `preorder_items`: al peso, la plata pactada y no precio × toques.
    /**
     * @param  array<string, mixed>  $t
     * @return array<int, float>
     */
    private function pactadoPorProducto(Preorden $fila, array $t): array
    {
        $lineas = $fila->lineas->values();
        $importes = [];

        foreach (array_values($t['items'] ?? []) as $n => $i) {
            $id = (int) ($i['product_id'] ?? 0);
            $alPeso = isset($lineas[$n]) && $lineas[$n]->requested_by_unit !== null;
            // Una fila de antes de guardar el peso no lo tiene: ahí manda la tarjeta, como antes.
            $importes[$id] = ($importes[$id] ?? 0.0) + ($alPeso ? $lineas[$n]->importe() : self::importe($i));
        }

        return $importes;
    }

    // Sumado por producto: repetir una línea no suma unidades ni peso al precio pactado.
    /**
     * @param  Collection<int, array<string, mixed>>  $pactado
     * @param  Collection<int, array<string, mixed>>  $pide
     * @param  array<int, float>  $importes
     */
    private function esLoPactado(Collection $pactado, Collection $pide, array $importes): bool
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
            // Cada línea al 100, como `LineaDePreorden::importe`: si no, $2.437 pedido no cabe en $2.400.
            $alPeso = $lineas->sum(fn ($p) => match (true) {
                ($p['pedido_por'] ?? null) === 'valor' => Pesos::alCien((float) ($p['requested_value'] ?? 0)),
                isset($p['requested_qty']) => Pesos::alCien($precio * (float) $p['requested_qty']),
                default => 0.0,
            });

            if ($alPeso > ($importes[$id] ?? 0.0) + 1) {
                return false;
            }
        }

        return true;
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

    // Venta escondida sin cobro hecho: el QR falló o quedó sin pagar, y se puede volver a pagar.
    public function cobroFallido(?int $ventaId): bool
    {
        return $ventaId !== null
            && DB::table('sales')->where('id', $ventaId)->where('status', 'draft')->exists()
            && ! DB::table('payments')->where('sale_id', $ventaId)->where('status', 'succeeded')->exists();
    }

    // El intento anterior se anula antes del nuevo: un pedido escondido por preorden, nunca dos.
    public function soltarIntentoAnterior(?int $ventaId): void
    {
        if (! $this->cobroFallido($ventaId)) {
            return;
        }

        // El ciclo de la venta suelta pago, entrega, reservas y créditos en el orden que exige la base.
        $venta = OrdersSales::find($ventaId);
        if ($venta !== null) {
            app(CicloDeLaVenta::class)->cancelar($venta, null, 'Se volvió a intentar el pago');
        }
    }

    // El cobro de la venta cambió (abierto, cobrado o caído): la tarjeta de su preorden se pone al día.
    public function refrescarPorVenta(int $ventaId, bool $cobroFallido = false): void
    {
        $fila = Preorden::where('sale_id', $ventaId)->lockForUpdate()->first();
        $m = $fila?->message_id === null ? null : Message::whereKey($fila->message_id)->lockForUpdate()->first();
        $t = $m === null ? null : self::tarjeta((string) $m->content);

        if ($fila === null || $m === null || $t === null) {
            return;
        }

        if ($cobroFallido) {
            $this->anotar($fila, null, 'cobro_fallido', ['order_id' => $ventaId], ['status' => self::CONFIRMADA]);
        }

        $this->copiarALaTarjeta($m, $fila, $t, $t['cancelada_por'] ?? null);
        self::anunciarTarjeta((int) $m->getKey());
    }

    /** @param  array<string, mixed>  $t */
    public function marcarPagada(Message $m, array $t, int $ventaId): void
    {
        $fila = $this->fila($m, true);

        if ($fila === null) {
            return;
        }

        $antes = ['status' => $fila->estado(), 'order_id' => $fila->sale_id];
        $fila->fill(['status' => 'confirmed', 'sale_id' => $ventaId, 'confirmed_at' => $fila->confirmed_at ?? now()])->save();
        $this->anotar($fila, $fila->buyer_user_id, 'pagada', $antes, ['status' => self::PAGADA, 'order_id' => $ventaId]);
        $this->copiarALaTarjeta($m, $fila, $t);
        self::anunciarTarjeta((int) $m->getKey());
    }

    // Con el chat abierto la tarjeta cambia sola al pagar; la app ignora el repetido si nada cambió.
    private static function anunciarTarjeta(int $messageId): void
    {
        // Tras el commit: se relee la tarjeta final y no se anuncia un pago que se deshizo.
        DB::afterCommit(function () use ($messageId): void {
            $m = Message::find($messageId);
            if ($m === null) {
                return;
            }
            try {
                broadcast(new MessageSent($m));
            } catch (\Throwable $e) {
                Log::warning('No se pudo anunciar la tarjeta de la preorden', ['error' => $e->getMessage()]);
            }
        });
    }

    private static function numero(mixed $valor): int|float
    {
        $n = (float) $valor;

        return $n == floor($n) ? (int) $n : $n;
    }
}
