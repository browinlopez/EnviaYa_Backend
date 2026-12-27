<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

function tarjetaConPrecio(Pedidos $e, float $precio, string $estado): array
{
    return ['type' => 'preorder', 'preorder_id' => 1733100009999, 'de' => 'cliente', 'status' => $estado,
        'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'quantity' => 2, 'price' => $precio]]];
}

function escribirleALaTienda(Pedidos $e, string $texto): int
{
    Sanctum::actingAs($e->vecino);

    return (int) test()->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => $texto,
    ])->assertCreated()->json('data.message_id');
}

it('la preorden que el cliente manda ya confirmada nace pendiente y no se puede pagar', function () {
    $e = Pedidos::armar();
    $mensaje = escribirleALaTienda($e, (string) json_encode(tarjetaConPrecio($e, 1, 'confirmed')));

    expect(DB::table('preorders')->where('message_id', $mensaje)->value('confirmed_at'))->toBeNull();
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], [
        'preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null,
    ])->assertJsonPath('reason', 'preorden_sin_confirmar');
});

it('un mensaje de texto no se convierte en preorden al editarlo', function () {
    $e = Pedidos::armar();
    $mensaje = escribirleALaTienda($e, 'Buenos días');

    $this->postJson('/v1/chats/updateMessage', [
        'message_id' => $mensaje, 'content' => tarjetaConPrecio($e, 1, 'confirmed'),
    ])->assertForbidden();
    expect(DB::table('messages')->where('id', $mensaje)->value('content'))->toBe('Buenos días');
});

it('al peso no hay promoción aunque la petición no diga cómo se pidió', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/negocio/promociones', ['texto' => '20% en queso', 'productos' => [$e->arroz->product_id, $e->queso->product_id],
        'tipo' => 'porcentaje', 'porcentaje' => 20, 'hasta' => 'semana'])->assertCreated();

    $id = (int) $e->pedir([['product_id' => $e->queso->product_id, 'amount' => 1000, 'requested_qty' => 0.5]],
        ['pickup' => true, 'address_id' => null])->assertCreated()->json('order.order_id');

    expect(DB::table('sale_discounts')->where('sale_id', $id)->where('type', 'promotion')->count())->toBe(0);
});

it('la tienda corrige el teléfono de su domiciliario pero no el correo con que entra', function () {
    $dueno = Personas::con(2);
    $repartidor = Personas::con(3);
    $antes = $repartidor->email;
    Gate::before(fn () => true);
    Sanctum::actingAs($dueno);
    $ruta = '/v1/domiciliaries/updateDomiciliary';

    $this->postJson($ruta, ['user_id' => $repartidor->getKey(), 'email' => 'otro@pruebas.vecipaya.com'])->assertUnprocessable();
    $this->postJson($ruta, ['user_id' => $repartidor->getKey(), 'email' => $antes, 'phone' => '3001234567'])->assertOk();
    expect($repartidor->fresh()->email)->toBe($antes)->and($repartidor->fresh()->phone)->toBe('3001234567');
});

it('ya no hay login web: ni la página ni el envío existen, y el API responde 401 en JSON', function () {
    $admin = Personas::con(4);
    $this->get('/login')->assertNotFound();
    $this->post('/login', ['email' => $admin->email, 'password' => Personas::CLAVE])->assertNotFound();
    expect(Auth::guard('web')->check())->toBeFalse();

    // Sin cabecera JSON también: antes redirigía a /login.
    $this->get('/v1/admin/marketing/push')->assertUnauthorized()->assertJsonStructure(['message']);
});

it('detrás del proxy cada quien tiene su propia IP, y desde internet no se puede fingir', function () {
    Route::get('/_ip', fn () => request()->ip());
    $con = fn (string $origen) => $this->call('GET', '/_ip', server: [
        'REMOTE_ADDR' => $origen, 'HTTP_X_FORWARDED_FOR' => '190.24.1.7'])->getContent();

    expect($con('10.0.1.5'))->toBe('190.24.1.7')->and($con('172.18.0.3'))->toBe('190.24.1.7')
        ->and($con('200.1.1.1'))->toBe('200.1.1.1');
});
