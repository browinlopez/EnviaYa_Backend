<?php

declare(strict_types=1);

namespace Tests\V3\Logistica;

use App\Models\Business;
use App\Models\User;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

// Pedidos en la calle sobre `Pedidos::armar()`: despachar, entregar y sumar domiciliarios.
final class Flota
{
    public static function domiId(User $domi): int
    {
        return (int) DB::table('couriers')->where('user_id', $domi->getKey())->value('id');
    }

    // Otro domiciliario disponible, vinculado a la tienda.
    public static function otroDomi(Business $negocio): User
    {
        $domi = Personas::con(3);
        DB::table('couriers')->where('user_id', $domi->getKey())->update(['is_available' => true]);
        DB::table('business_couriers')->insert(['business_id' => $negocio->id, 'courier_id' => self::domiId($domi), 'status' => 1]);

        return $domi;
    }

    // Un pedido aceptado (2), listo para que alguien lo tome.
    public static function aceptado(Pedidos $e, int $unidades = 1): int
    {
        $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, $unidades)])->assertCreated()->json('order.order_id');
        $e->mover($e->dueno, $id, 2)->assertOk();

        return $id;
    }

    // Un pedido en camino (3) con el domiciliario de la tienda; lo despacha la tienda.
    public static function despachado(Pedidos $e, ?User $domi = null, int $unidades = 1): int
    {
        $id = self::aceptado($e, $unidades);
        $domi ??= $e->domi;
        $e->mover($e->dueno, $id, 3, ['user_id' => $domi->getKey()])->assertOk();

        return $id;
    }

    public static function entregar(Pedidos $e, int $id, User $domi): void
    {
        $e->mover($domi, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk()->assertJsonPath('order.state', 4);
    }

    /** @return list<string> */
    public static function eventos(int $venta): array
    {
        return DB::table('delivery_events as e')
            ->join('delivery_assignments as a', 'a.id', '=', 'e.delivery_assignment_id')
            ->where('a.sale_id', $venta)->orderBy('e.id')->pluck('e.event_type')->all();
    }

    public static function como(User $quien): void
    {
        Sanctum::actingAs($quien);
    }
}
