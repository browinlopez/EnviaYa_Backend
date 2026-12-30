<?php

declare(strict_types=1);

use App\Models\Business;
use App\Services\Negocios\HorarioDelNegocio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

// Un domingo 27-12 a las 9:10 p. m., como la noche en que Mercadito Búho se quedó cerrado.
// Año lejano: con el de hoy, la reserva de 48 horas queda vencida para el reloj de la base.
beforeEach(fn () => Carbon::setTestNow(Carbon::parse('2099-12-27 21:10', 'America/Bogota')));

afterEach(fn () => Carbon::setTestNow());

// Lo que quedó guardado en producción: «9:30» en la mañana, no en la noche.
function horarioConCierreDeMañana(Business $negocio): void
{
    app(HorarioDelNegocio::class)->guardar((int) $negocio->getKey(), array_fill_keys(range(1, 6), [['abre' => '07:00', 'cierra' => '09:30']])
        + [7 => [['abre' => '08:00', 'cierra' => '09:30']]]);
}

function tarjetaDelCliente(Pedidos $e, string $de = 'cliente'): array
{
    return [
        'type' => 'preorder', 'preorder_id' => 1733100009000, 'de' => $de, 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 1, 'price' => 3500]],
        'total' => 3500,
    ];
}

it('cerrar a las 9:30 de la mañana deja la tienda cerrada a las 9:10 de la noche; a las 9:30 p. m., abierta', function () {
    $e = Pedidos::armar();
    horarioConCierreDeMañana($e->negocio);

    expect($e->negocio->fresh()->recibiendo_ahora)->toBeFalse();

    app(HorarioDelNegocio::class)->guardar((int) $e->negocio->getKey(), array_fill_keys(range(1, 7), [['abre' => '07:00', 'cierra' => '21:30']]));

    expect($e->negocio->fresh()->recibiendo_ahora)->toBeTrue();
});

it('con la tienda cerrada el pedido se rechaza y dice a qué hora abre', function () {
    $e = Pedidos::armar();
    horarioConCierreDeMañana($e->negocio);

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertStatus(422)
        ->assertJsonPath('reason', 'negocio_cerrado')
        ->assertJsonPath('message', 'La tienda está cerrada por ahora. Abre mañana a las 7:00 a. m.');

    expect(DB::table('sales')->where('business_id', $e->negocio->id)->count())->toBe(0);
});

it('con la tienda cerrada tampoco se cotiza el carrito', function () {
    $e = Pedidos::armar();
    horarioConCierreDeMañana($e->negocio);
    Sanctum::actingAs($e->vecino);

    $r = $this->postJson('/v1/orders/cotizar', [
        'busines_id' => $e->negocio->id, 'products' => [Pedidos::unidades($e->arroz->product_id, 1)], 'pickup' => true,
    ])->assertStatus(422)->assertJsonPath('reason', 'negocio_cerrado');

    expect(Carbon::parse($r->json('abre_de_nuevo'))->timezone('America/Bogota')->format('Y-m-d H:i'))->toBe('2099-12-28 07:00');
});

it('en pausa lo dice distinto del horario', function () {
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['is_accepting_orders' => false]);

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertStatus(422)
        ->assertJsonPath('reason', 'negocio_cerrado')
        ->assertJsonPath('message', 'La tienda está en pausa y no recibe pedidos por ahora. Puedes pedir cuando abra o escoger otra.');
});

it('el cliente no le manda su pedido al tendero por el chat con la tienda cerrada', function () {
    $e = Pedidos::armar();
    horarioConCierreDeMañana($e->negocio);
    Sanctum::actingAs($e->vecino);

    $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode(tarjetaDelCliente($e)),
    ])->assertStatus(422)->assertJsonPath('reason', 'negocio_cerrado');

    expect(DB::table('preorders')->where('business_id', $e->negocio->id)->count())->toBe(0);
});

it('la preorden confirmada no se paga con la tienda cerrada, y se paga cuando abre', function () {
    Carbon::setTestNow(Carbon::parse('2099-12-27 09:00', 'America/Bogota'));
    $e = Pedidos::armar();
    horarioConCierreDeMañana($e->negocio);
    $tarjeta = tarjetaDelCliente($e);

    Sanctum::actingAs($e->vecino);
    $mensaje = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');

    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$tarjeta, 'status' => 'confirmed']])
        ->assertOk();

    $pagar = fn () => $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [
        'preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null,
    ]);

    Carbon::setTestNow(Carbon::parse('2099-12-27 21:10', 'America/Bogota'));
    $pagar()->assertStatus(422)->assertJsonPath('reason', 'negocio_cerrado');
    expect(DB::table('preorders')->where('message_id', $mensaje)->value('sale_id'))->toBeNull();

    Carbon::setTestNow(Carbon::parse('2099-12-28 08:00', 'America/Bogota'));
    $pagar()->assertCreated();
});

it('el tendero sí puede mandar su preorden con la tienda cerrada: se paga al abrir', function () {
    $e = Pedidos::armar();
    horarioConCierreDeMañana($e->negocio);
    Sanctum::actingAs($e->dueno);

    $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->dueno->getKey(), 'recipient_id' => $e->vecino->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode(tarjetaDelCliente($e, 'negocio')),
    ])->assertCreated();
});
