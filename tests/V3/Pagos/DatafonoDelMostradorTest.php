<?php

declare(strict_types=1);

use App\Models\Payment\BoldTerminal;
use App\Services\Ajustes;
use App\Services\MediosDePago;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Datafono;
use Tests\V3\Ventas\Pedidos;

beforeEach(function () {
    Ajustes::olvidar();
    MediosDePago::olvidar();
    Datafono::falso();
    Datafono::encender();
    config(['audit.console' => true]);
});

/** @param array<string, mixed> $extra */
function ventaDeMostradorConDatafono(int $productoId, array $extra = []): TestResponse
{
    return test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $productoId, 'amount' => 2]], 'forma_de_pago' => 'datafono',
    ] + $extra, ['Idempotency-Key' => (string) Str::uuid()]);
}

function marcarDelMostrador(int $id, bool $si = true): TestResponse
{
    return test()->putJson("/v1/negocio/datafonos/{$id}/mostrador", ['en_mostrador' => $si]);
}

it('marcar otro datáfono del Mostrador desmarca el anterior y queda en la bitácora', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $a = Datafono::guardar($negocio->id, 'SERIAL-A');
    $b = Datafono::guardar($negocio->id, 'SERIAL-B');
    Sanctum::actingAs($dueno);

    marcarDelMostrador($a)->assertOk()->assertJsonPath('guardados.0.en_mostrador', true)
        ->assertJsonPath('guardados.1.en_mostrador', false);
    marcarDelMostrador($b)->assertOk()->assertJsonPath('guardados.0.en_mostrador', false)
        ->assertJsonPath('guardados.1.en_mostrador', true);
    // Desmarcar uno que no es el del Mostrador no toca el que sí lo es.
    marcarDelMostrador($a, false)->assertOk()->assertJsonPath('guardados.1.en_mostrador', true);
    marcarDelMostrador($b, false)->assertOk()->assertJsonPath('guardados.1.en_mostrador', false);
    $this->putJson("/v1/negocio/datafonos/{$a}/mostrador", [])->assertStatus(422);

    $bitacora = DB::table('business_staff_log')->where('business_id', $negocio->id)->orderBy('id')->get();
    expect($bitacora)->toHaveCount(4)
        ->and($bitacora->pluck('action')->unique()->values()->all())->toBe(['datafono_mostrador'])
        ->and(json_decode((string) $bitacora[1]->detail, true))->toEqual(['datafono' => $b, 'antes' => $a, 'ahora' => $b])
        ->and(DB::table('audit.audits_panel')->where('auditable_type', BoldTerminal::class)
            ->where('event', 'datafono_del_mostrador')->count())->toBe(3);
});

it('la base no deja dos datáfonos del Mostrador en la misma tienda', function () {
    [, $negocio] = Tiendas::conDueno();
    $a = Datafono::guardar($negocio->id, 'SERIAL-A');
    $b = Datafono::guardar($negocio->id, 'SERIAL-B');
    DB::table('bold_terminals')->where('id', $a)->update(['en_mostrador' => true]);

    expect(fn () => DB::table('bold_terminals')->where('id', $b)->update(['en_mostrador' => true]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('una tienda no marca el datáfono de otra', function () {
    [, $negocio] = Tiendas::conDueno();
    $ajeno = Datafono::guardar($negocio->id, 'SERIAL-A');
    [$otroDueno] = Tiendas::conDueno();

    Sanctum::actingAs($otroDueno);
    marcarDelMostrador($ajeno)->assertNotFound();
    expect(DB::table('bold_terminals')->where('id', $ajeno)->value('en_mostrador'))->toBeFalse();
});

it('con varios datáfonos, el Mostrador cobra con el suyo sin preguntar y respeta «Con tarjeta»', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Datafono::guardar($negocio->id, 'SERIAL-A');
    $b = Datafono::guardar($negocio->id, 'SERIAL-B');
    Sanctum::actingAs($dueno);

    // Sin marcar, pregunta cuál, como antes.
    ventaDeMostradorConDatafono($arroz->product_id)->assertStatus(422)->assertJsonPath('code', 'datafono_por_escoger');
    $this->getJson('/v1/negocio/ventas-mostrador/formas-de-pago')->assertOk()
        ->assertJsonPath('data.2.forma', 'datafono')->assertJsonPath('data.2.del_mostrador', null);

    marcarDelMostrador($b)->assertOk();
    $this->getJson('/v1/negocio/ventas-mostrador/formas-de-pago')->assertOk()
        ->assertJsonPath('data.2.del_mostrador', ['id' => $b, 'name' => 'Datáfono SERIAL-B'])
        ->assertJsonPath('data.2.datafonos.1.en_mostrador', true);

    ventaDeMostradorConDatafono($arroz->product_id)->assertCreated()
        ->assertJsonPath('data.datafono', ['id' => $b, 'name' => 'Datáfono SERIAL-B'])->assertJsonPath('data.medio', 'qr');
    ventaDeMostradorConDatafono($arroz->product_id, ['medio' => 'tarjeta'])->assertCreated()
        ->assertJsonPath('data.datafono.id', $b)->assertJsonPath('data.medio', 'tarjeta');

    expect(array_column(Datafono::$enviados, 'terminal_serial'))->toBe(['SERIAL-B', 'SERIAL-B'])
        ->and(array_column(Datafono::$enviados, 'payment_method'))->toBe(['PAY_BY_QR_BOLD', 'POS']);
});

it('el cierre separa lo del datáfono del Mostrador de lo de los domiciliarios, y cuadra', function () {
    $e = Pedidos::armar();
    $arroz = Surtido::oferta($e->negocio, 3500, 10);
    $id = Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    DB::table('bold_terminals')->where('id', $id)->update(['name' => 'El de la caja', 'en_mostrador' => true]);

    // El mismo datáfono cobra en el Mostrador y en la puerta: es compartible.
    Sanctum::actingAs($e->dueno);
    $venta = (int) ventaDeMostradorConDatafono($arroz->product_id)->assertCreated()->json('data.venta_id');
    Datafono::avisar(Datafono::aviso("MDT-{$venta}"))->assertOk();

    $pedido = Datafono::enCamino($e);
    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$pedido}/cobro-datafono")->assertCreated();
    Datafono::avisar(Datafono::aviso("DAT-{$pedido}"))->assertOk();
    Flota::entregar($e, $pedido, $e->domi);
    $enLaPuerta = (float) DB::table('sales')->where('id', $pedido)->value('total');

    Sanctum::actingAs($e->dueno);
    $c = $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->json();

    expect($c['con_datafono']['mostrador'])->toBe(['total' => 7000, 'ventas' => 1,
        'datafonos' => [['id' => $id, 'name' => 'El de la caja', 'total' => 7000, 'ventas' => 1]]])
        ->and((float) $c['con_datafono']['domiciliarios']['total'])->toBe($enLaPuerta)
        ->and($c['con_datafono']['domiciliarios']['pedidos'])->toBe(1)
        // Cabe en lo que el Cierre ya llama «Con QR o datáfono».
        ->and((float) $c['mostrador']['qr'])->toBe(7000.0)
        ->and((float) $c['por_forma']['qr']['cobrado'])->toBe($enLaPuerta);

    $this->getJson('/v1/negocio/datafonos')->assertOk()
        ->assertJsonPath('guardados.0.en_mostrador', true)
        ->assertJsonPath('guardados.0.cobrado_hoy_mostrador', 7000)
        ->assertJsonPath('guardados.0.cobrado_hoy', fn ($v) => (float) $v === round(7000 + $enLaPuerta, 2));
});

it('el Administrador ve cuál es el del Mostrador, y quitarlo de la tienda lo desmarca', function () {
    [, $negocio] = Tiendas::conDueno();
    $id = Datafono::guardar($negocio->id, 'SERIAL-A');
    DB::table('bold_terminals')->where('id', $id)->update(['en_mostrador' => true]);

    Sanctum::actingAs(Personas::con(4));
    $this->getJson("/v1/admin/businesses/{$negocio->id}/datafonos")->assertOk()
        ->assertJsonPath('data.0.en_mostrador', true)->assertJsonPath('data.0.cobrado_hoy', 0);

    $this->deleteJson("/v1/admin/businesses/{$negocio->id}/datafonos/{$id}")->assertOk();
    $fila = DB::table('bold_terminals')->where('id', $id)->first();
    expect($fila->deleted_at)->not->toBeNull()->and($fila->en_mostrador)->toBeFalse();
});

it('se le da un datáfono a todos los domiciliarios activos de una vez, y no a los que lleguen después', function () {
    $e = Pedidos::armar();
    $otro = Flota::otroDomi($e->negocio);
    $inactivo = Flota::otroDomi($e->negocio);
    DB::table('business_couriers')->where('courier_id', Flota::domiId($inactivo))->update(['status' => 0]);
    $id = Datafono::guardar($e->negocio->id, 'SERIAL-A');
    $otroDatafono = Datafono::guardar($e->negocio->id, 'SERIAL-B', $e->domi);
    Sanctum::actingAs($e->dueno);

    $this->putJson("/v1/negocio/datafonos/{$id}/domiciliarios", ['todos' => true])->assertOk()
        ->assertJsonPath('id', $id)->assertJsonCount(2, 'domiciliarios');
    $llevan = DB::table('courier_bold_terminal')->where('bold_terminal_id', $id)->pluck('courier_id')->sort()->values()->all();
    expect($llevan)->toBe(collect([Flota::domiId($e->domi), Flota::domiId($otro)])->sort()->values()->all())
        // El otro datáfono que ya llevaba se queda.
        ->and(DB::table('courier_bold_terminal')->where('bold_terminal_id', $otroDatafono)->count())->toBe(1);

    Flota::otroDomi($e->negocio);
    expect(DB::table('courier_bold_terminal')->where('bold_terminal_id', $id)->count())->toBe(2);

    // La lista exacta reemplaza a quienes lo llevan; vacía, no lo lleva nadie.
    $this->putJson("/v1/negocio/datafonos/{$id}/domiciliarios", ['domiciliarios' => [Flota::domiId($otro)]])->assertOk()
        ->assertJsonCount(1, 'domiciliarios');
    $this->putJson("/v1/negocio/datafonos/{$id}/domiciliarios", ['domiciliarios' => [Flota::domiId($inactivo)]])
        ->assertStatus(422)->assertJsonPath('message', 'Uno de esos domiciliarios no es de tu tienda.');
    $this->putJson("/v1/negocio/datafonos/{$id}/domiciliarios", [])->assertStatus(422);
    $this->putJson("/v1/negocio/datafonos/{$id}/domiciliarios", ['domiciliarios' => []])->assertOk()
        ->assertJsonCount(0, 'domiciliarios');

    $bitacora = DB::table('business_staff_log')->where('business_id', $e->negocio->id)
        ->where('action', 'datafono_domiciliarios')->orderBy('id')->get();
    expect($bitacora)->toHaveCount(3)
        ->and(json_decode((string) $bitacora[0]->detail, true)['todos'])->toBeTrue();
});

it('una tienda no reparte el datáfono de otra', function () {
    $e = Pedidos::armar();
    $id = Datafono::guardar($e->negocio->id, 'SERIAL-A');
    [$otroDueno] = Tiendas::conDueno();

    Sanctum::actingAs($otroDueno);
    $this->putJson("/v1/negocio/datafonos/{$id}/domiciliarios", ['todos' => true])->assertNotFound();
    expect(DB::table('courier_bold_terminal')->where('bold_terminal_id', $id)->count())->toBe(0);
});
