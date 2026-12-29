<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Domiciliary;
use App\Models\Order\OrdersSales;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/* El código vive en la BASE: en caché, con Redis caído se emitía y no validaba. */
class AccesoAlConjunto
{
    /* Cinco minutos: lo que se tarda en llegar de la moto a la portería. */
    public const VIGENCIA_SEGUNDOS = 300;

    private const TABLA = 'complex_access_codes';

    /**
     * Un código nuevo para este domiciliario.
     *
     * Se invalida el anterior: si valieran varios a la vez, uno filtrado
     * seguiría sirviendo aunque la persona ya hubiera pedido otro.
     */
    public function generar(Domiciliary $domiciliario): array
    {
        $vence = now()->addSeconds(self::VIGENCIA_SEGUNDOS);

        // Sin caracteres ambiguos: este código se dicta en voz alta cuando la
        // cámara del celador no lee bien.
        $codigo = strtoupper(Str::random(8));

        DB::transaction(function () use ($domiciliario, $codigo, $vence) {
            // Marcado y no borrado: el índice parcial deja uno vivo por persona, y queda rastro.
            DB::table(self::TABLA)
                ->where('domiciliary_id', $domiciliario->domiciliary_id)
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            DB::table(self::TABLA)->insert([
                'domiciliary_id' => $domiciliario->domiciliary_id,
                'code' => $codigo,
                'expires_at' => $vence,
            ]);
        });

        // Higiene, no seguridad: lo caducado ya no vale por `expires_at`.
        DB::table(self::TABLA)->where('expires_at', '<', now()->subDay())->delete();

        return [
            'code' => $codigo,
            'expires_in' => self::VIGENCIA_SEGUNDOS,
            'expires_at' => $vence->toIso8601String(),
        ];
    }

    /** Quién es el dueño de este código, SIN gastarlo: al rechazado no se le quema. */
    public function duenoDelCodigo(string $codigo): ?Domiciliary
    {
        $id = DB::table(self::TABLA)
            ->where('code', strtoupper(trim($codigo)))
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->value('domiciliary_id');

        return $id ? Domiciliary::find($id) : null;
    }

    /* UPDATE condicionado y no leer-luego-escribir: dos celadores no anotan dos entradas. */
    public function gastarCodigo(string $codigo): bool
    {
        return DB::table(self::TABLA)
            ->where('code', strtoupper(trim($codigo)))
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->update(['used_at' => now()]) === 1;
    }

    /** El dueño de un código vigente, gastándolo. */
    public function resolverCodigo(string $codigo): ?Domiciliary
    {
        $domiciliario = $this->duenoDelCodigo($codigo);

        return $domiciliario && $this->gastarCodigo($codigo) ? $domiciliario : null;
    }

    /**
     * Si la plataforma lo retiró: la ficha de domiciliario apagada o la
     * cuenta deshabilitada. Cualquiera de las dos cierra la puerta aunque
     * lleve pedidos en camino.
     */
    public function estaDesactivado(Domiciliary $domiciliario): bool
    {
        if (! (int) $domiciliario->state) {
            return true;
        }

        $cuenta = DB::table('users')->where('id', $domiciliario->user_id)->value('status');

        return $cuenta !== null && ! (int) $cuenta;
    }

    /* Se admite porque un teléfono sin batería no puede dejar a nadie sin entregar. */
    public function resolverCedula(string $cedula): ?Domiciliary
    {
        return Domiciliary::where('document', trim($cedula))->first();
    }

    // Lo ve debajo de su QR: con varios pedidos, así sabe a qué puertas va antes de llegar.
    /**
     * @return list<array{complex_id: ?int, complex_name: ?string, orders: list<array<string, mixed>>}>
     */
    public function pedidosQueLleva(Domiciliary $domiciliario): array
    {
        return OrdersSales::query()
            ->queLleva((int) $domiciliario->domiciliary_id)
            ->enEstado(OrdersSales::EN_CAMINO)
            ->with(['direccion', 'business:id,name,logo', 'address.complex', 'pago'])
            ->orderBy('sales.id')
            ->get()
            ->toBase()
            ->groupBy(fn (OrdersSales $o) => (int) $o->address?->complex_id)
            // Los conjuntos primero: el código sirve en la portería, no en una casa.
            ->sortKeysDesc()
            ->map(fn ($pedidos, $complexId) => [
                'complex_id' => $complexId ?: null,
                'complex_name' => $pedidos->first()->address?->complex?->name,
                'orders' => $pedidos->map(fn (OrdersSales $o) => [
                    'orderSales_id' => (int) $o->id,
                    'methods_id' => $o->methods_id,
                    'tower' => $o->direccion?->tower,
                    'apartment' => $o->direccion?->apartment,
                    'business_name' => $o->business?->name,
                    'business_logo' => $o->business?->logo,
                ])->values()->all(),
            ])->values()->all();
    }

    /**
     * Los pedidos que este domiciliario lleva HACIA ESE CONJUNTO ahora mismo.
     *
     * Es la funcionalidad entera: si no lleva ninguno, no tiene por qué entrar.
     *
     * Se mira la DIRECCIÓN DE ENTREGA del pedido y no el conjunto del
     * comprador. Alguien puede vivir en un conjunto y pedir a la oficina, o al
     * revés; lo que le da derecho a entrar es a dónde va el paquete.
     */
    /**
     * Los pedidos que este domiciliario lleva a ESTE conjunto.
     *
     * Devuelve además de dónde viene cada uno y qué trae dentro.
     *
     * SOBRE EL CONTENIDO: lo pidió expresamente el producto, para que el
     * celador pueda comprobar que lo que entra coincide con lo que se anunció.
     * Va aparte —`items`— y la interfaz lo enseña plegado, porque no hace
     * falta para dejar entrar y hay negocios donde sí es delicado: este mismo
     * conjunto recibe pedidos de una droguería, y la lista de medicamentos de
     * un apartamento no es asunto de la portería. Quien lo despliega deja
     * constancia de que lo hizo a propósito.
     *
     * SIN DINERO: ni el total del pedido ni el precio de cada producto. La
     * portería ve el número, la tienda, la puerta y, plegado, qué cosas trae;
     * nunca cuánto pagó el vecino. `methods_id` sí va: «cobra al entregar» o
     * «ya pagado» le dice al celador si el domiciliario sale con efectivo.
     */
    public function pedidosEnElConjunto(Domiciliary $domiciliario, int $complexId): Collection
    {
        // La puerta es la copia de la dirección en la venta; el conjunto, el de la dirección guardada.
        return OrdersSales::query()
            ->queLleva((int) $domiciliario->domiciliary_id)
            ->enEstado(OrdersSales::EN_CAMINO)
            ->whereHas('address', fn ($q) => $q->where('user_addresses.complex_id', $complexId))
            ->with(['direccion', 'business:id,name,logo', 'details', 'pago'])
            ->orderBy('sales.id')
            ->get()
            ->toBase()
            ->map(function (OrdersSales $o): array {
                $items = $o->details->map(fn ($i) => [
                    'name' => $i->product_name,
                    'amount' => $i->amount,
                    'sale_unit' => $i->sale_unit,
                    'qty_requested' => $i->qty_requested === null ? null : (float) $i->qty_requested,
                    'qty_final' => $i->qty_final === null ? null : (float) $i->qty_final,
                ])->values();

                return [
                    'orderSales_id' => (int) $o->id,
                    'methods_id' => $o->methods_id,
                    'tower' => $o->direccion?->tower,
                    'apartment' => $o->direccion?->apartment,
                    'business_name' => $o->business?->name,
                    'business_logo' => $o->business?->logo,
                    'items' => $items,
                    'items_count' => $items->sum('amount'),
                ];
            });
    }
}
