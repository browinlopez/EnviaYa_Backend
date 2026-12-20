<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use App\Support\CorreoParaBold;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Bold::falso());

function cobroEnviadoABold(): array
{
    $cobro = null;
    Http::assertSent(function ($r) use (&$cobro) {
        if ($r->method() === 'POST' && str_ends_with($r->url(), '/v1/payment')) {
            $cobro = $r->data();
        }

        return true;
    });

    return (array) $cobro;
}

it('con Nequi le manda a Bold el celular donde se aprueba y el pedido espera el cobro', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [
        'methods_id' => 6, 'payment_method' => ['phone' => '3001234567'],
    ])->assertCreated()->json('order.order_id');

    expect(cobroEnviadoABold()['payment_method'])->toBe(['name' => 'NEQUI', 'phone' => '3001234567'])
        ->and(OrdersSales::find($id)->payment_state)->toBe('pending_online');
});

it('Nequi sin un celular válido no abre el cobro', function () {
    $e = Pedidos::armar();
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 6, 'payment_method' => ['phone' => '12345']])
        ->assertStatus(422)->assertJsonValidationErrors('payment_method.phone');
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 6])->assertStatus(422);
});

it('PSE va con el documento real de quien paga', function () {
    $e = Pedidos::armar();
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [
        'methods_id' => 4,
        'payment_method' => ['bank_code' => 1507, 'bank_name' => 'NEQUI'],
        'payer' => ['document_type' => 'CEDULA_EXTRANJERIA', 'document_number' => '98.765.432', 'name' => 'Otro'],
    ])->assertCreated();

    $cobro = cobroEnviadoABold();
    expect($cobro['payment_method'])->toBe(['name' => 'PSE', 'bank_code' => 1507, 'bank_name' => 'NEQUI'])
        ->and($cobro['payer']['document_type'])->toBe('CEDULA_EXTRANJERIA')
        ->and($cobro['payer']['document_number'])->toBe('98765432')
        ->and($cobro['payer']['person_type'])->toBe('NATURAL_PERSON')
        ->and($cobro['payer']['name'])->not->toBe('Otro');
});

it('PSE sin documento o sin banco no abre el cobro', function () {
    $e = Pedidos::armar();
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [
        'methods_id' => 4, 'payment_method' => ['bank_code' => 1007, 'bank_name' => 'BANCOLOMBIA'],
    ])->assertStatus(422)->assertJsonValidationErrors(['payer.document_type', 'payer.document_number']);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [
        'methods_id' => 4, 'payer' => ['document_type' => 'CEDULA', 'document_number' => '1047123456'],
    ])->assertStatus(422);
});

it('un medio apagado en el panel no se puede usar, ni desde una app vieja', function () {
    $e = Pedidos::armar();
    DB::table('payment_methods')->where('id', 6)->update(['status' => 0]);

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 6, 'payment_method' => ['phone' => '3001234567']])
        ->assertStatus(422)->assertJsonPath('message', 'Este método de pago no está disponible por el momento. Intenta con otro método.');
});

it('con un correo que Bold no acepta, avisa cuál es antes de armar el pedido', function () {
    $e = Pedidos::armar();
    DB::table('users')->where('id', $e->vecino->getKey())->update(['email' => 'juana@correo.test']);
    $e->vecino->refresh();

    $antes = DB::table('sales')->count();
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 5])
        ->assertStatus(422)->assertJsonPath('reason', 'correo_invalido')
        ->assertJsonPath('message', 'Tu correo «juana@correo.test» no es válido para pagar en línea. Corrígelo en tu perfil, en Información personal, o paga en efectivo.');
    expect(DB::table('sales')->where('buyer_id', $e->comprador->id ?? 0)->count())->toBe(0);

    // En efectivo el correo no importa.
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 1])->assertCreated();
});

it('si Bold rechaza un dato de la persona, el mensaje dice cuál', function () {
    $e = Pedidos::armar();
    Http::swap(new Factory);
    Http::fake(['*/v1/payment-intent' => Http::response(['status_code' => 'PI_001', 'message' => 'customer: value is not a valid email address'], 400)]);

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 5])
        ->assertStatus(422)->assertJsonPath('reason', 'correo_invalido');
});

it('el correo válido para Bold', function (string $correo, bool $vale) {
    expect(CorreoParaBold::valido($correo))->toBe($vale);
})->with([
    ['ana@gmail.com', true], ['ana.perez@empresa.com.co', true], ['ana@correo.test', false],
    ['ana@gmail', false], ['ana gmail.com', false], ['', false], ['ana@dominio.c', false],
]);

it('no se registra ni se cambia a un correo que después no serviría para pagar', function () {
    foreach (['ana@gmail', 'ana@correo.test'] as $malo) {
        $this->postJson('/v1/register', ['name' => 'Ana', 'email' => $malo, 'password' => 'secreta123', 'consentimiento' => true])
            ->assertStatus(422)->assertJsonValidationErrors('email');
    }
});
