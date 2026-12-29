<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Ventas\Pedidos;

// Borrado suave: al cambiar la preorden, lo que sigue conserva su renglón y lo quitado se marca.

/** @param list<array<string, mixed>> $items */
function cambiarSinBorrar(object $quien, int $mensaje, array $items, array $mas = ['status' => 'pending']): void
{
    Sanctum::actingAs($quien);
    $tarjeta = json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true);

    test()->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje,
        'content' => [...$tarjeta, ...$mas, 'items' => $items]])->assertOk();
}

function renglonesDe(int $preorden): array
{
    return DB::table('preorder_items')->where('preorder_id', $preorden)->orderBy('id')
        ->get(['id', 'product_id', 'quantity', 'position', 'removed_at', 'removed_by'])
        ->keyBy('product_id')->all();
}

it('el cliente cambia el pedido y nada se borra: lo quitado queda marcado con fecha y quién', function () {
    $e = Pedidos::armar();
    $azucar = Surtido::oferta($e->negocio, 3000, 10);
    $leche = Surtido::oferta($e->negocio, 4500, 10);
    $pan = Surtido::oferta($e->negocio, 5000, 10);
    $linea = fn (object $o, string $nombre, int $cuantos, int $precio) => ['product_id' => $o->product_id, 'name' => $nombre, 'quantity' => $cuantos, 'price' => $precio];

    Sanctum::actingAs($e->dueno);
    $tarjeta = ['type' => 'preorder', 'preorder_id' => 1733100007711, 'de' => 'negocio', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [$linea($e->arroz, 'Arroz', 1, 3500), $linea($leche, 'Leche', 2, 4500), $linea($azucar, 'Azúcar', 1, 3000)]];
    $mensaje = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->dueno->getKey(), 'recipient_id' => $e->vecino->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');
    $preorden = (int) DB::table('preorders')->where('message_id', $mensaje)->value('id');
    $antes = renglonesDe($preorden);

    cambiarSinBorrar($e->vecino, $mensaje, [$linea($e->arroz, 'Arroz', 2, 3500), $linea($leche, 'Leche', 2, 4500), [...$linea($pan, 'Pan', 1, 5000), 'agrega' => true]]);

    $ahora = renglonesDe($preorden);
    [$a, $l, $z, $p] = [$e->arroz->product_id, $leche->product_id, $azucar->product_id, $pan->product_id];
    expect($ahora)->toHaveCount(4)
        // El arroz y la leche siguen en su mismo renglón; el arroz con la cantidad nueva.
        ->and($ahora[$a]->id)->toBe($antes[$a]->id)
        ->and((float) $ahora[$a]->quantity)->toBe(2.0)
        ->and($ahora[$l]->id)->toBe($antes[$l]->id)
        ->and($ahora[$z]->removed_at)->not->toBeNull()
        ->and((int) $ahora[$z]->removed_by)->toBe((int) $e->vecino->getKey())
        ->and($ahora[$p]->removed_at)->toBeNull()
        ->and([$ahora[$a]->position, $ahora[$l]->position, $ahora[$p]->position])->toBe([0, 1, 2]);

    // El total cuenta solo lo vigente: 2 × 3.500 + 2 × 4.500 + 5.000.
    expect((float) DB::table('v_preorder_totals')->where('preorder_id', $preorden)->value('quoted_total'))->toBe(21000.0);

    // La tienda lo ajusta y vuelve a poner el azúcar: renglón nuevo, el quitado se queda como estaba.
    cambiarSinBorrar($e->dueno, $mensaje, [$linea($e->arroz, 'Arroz', 2, 3500), $linea($leche, 'Leche', 2, 4500), $linea($pan, 'Pan', 1, 5000), [...$linea($azucar, 'Azúcar', 1, 3000), 'agrega' => true]], ['status' => 'confirmed', 'ajustada' => true]);

    $azucares = DB::table('preorder_items')->where('preorder_id', $preorden)->where('product_id', $azucar->product_id)->orderBy('id')->get();
    expect($azucares)->toHaveCount(2)
        ->and($azucares[0]->removed_at)->not->toBeNull()
        ->and($azucares[1]->removed_at)->toBeNull();
});

it('el sistema ya no puede borrar renglones de la preorden', function () {
    expect(fn () => DB::table('preorder_items')->where('id', -1)->delete())->toThrow(QueryException::class);
});
