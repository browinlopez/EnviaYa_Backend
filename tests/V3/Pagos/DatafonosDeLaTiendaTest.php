<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Datafono;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Datafono::falso());

it('la tienda ve solo los suyos, sin los de la cuenta de Bold, y no los agrega ni los quita', function () {
    $e = Pedidos::armar();
    $id = Datafono::guardar($e->negocio->id, 'SERIAL-A');

    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/negocio/datafonos')->assertOk()
        ->assertJsonPath('configurado', true)->assertJsonPath('error_de_bold', null)
        ->assertJsonCount(1, 'guardados')->assertJsonPath('guardados.0.serial', 'SERIAL-A')
        ->assertJsonPath('disponibles', []);
    // La lista ya no le pregunta a Bold: los de la cuenta los ve el Administrador.
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'binded-terminals'));

    $this->postJson('/v1/negocio/datafonos', ['serial' => 'SERIAL-C'])->assertForbidden()
        ->assertJsonPath('message', 'Los datáfonos los asigna VeciPa\'Ya.');
    $this->deleteJson("/v1/negocio/datafonos/{$id}")->assertForbidden()
        ->assertJsonPath('message', 'Los datáfonos los asigna VeciPa\'Ya.');
    expect(DB::table('bold_terminals')->where('business_id', $e->negocio->id)->whereNull('deleted_at')->count())->toBe(1);
});

it('la tienda le pone nombre a su datáfono y se lo da a un domiciliario a la vez', function () {
    $e = Pedidos::armar();
    $otro = Flota::otroDomi($e->negocio);
    $id = Datafono::guardar($e->negocio->id, 'SERIAL-C');

    Sanctum::actingAs($e->dueno);
    $this->putJson("/v1/negocio/datafonos/{$id}", ['name' => 'El de la moto'])->assertOk()
        ->assertJsonPath('id', $id)->assertJsonPath('name', 'El de la moto')->assertJsonPath('serial', 'SERIAL-C');
    // Sin nombre vuelve al de los últimos del serial; el nombre se pide aunque venga vacío.
    $this->putJson("/v1/negocio/datafonos/{$id}", ['name' => null])->assertOk()->assertJsonPath('name', 'Datáfono AL-C');
    $this->putJson("/v1/negocio/datafonos/{$id}", [])->assertStatus(422);
    $this->putJson("/v1/negocio/datafonos/{$id}", ['name' => str_repeat('a', 121)])->assertStatus(422);

    foreach ([$e->domi, $otro] as $domi) {
        $this->putJson('/v1/negocio/domiciliarios/'.Flota::domiId($domi).'/datafonos', ['datafonos' => [$id]])->assertOk()
            ->assertJsonPath('datafonos.0.id', $id);
    }
    // Lo lleva uno solo: el último que lo recibió.
    $this->getJson('/v1/negocio/datafonos')->assertOk()
        ->assertJsonPath('guardados.0.domiciliarios', [['id' => Flota::domiId($otro), 'name' => $otro->name]]);

    $this->putJson('/v1/negocio/domiciliarios/'.Flota::domiId($otro).'/datafonos', ['datafonos' => []])->assertOk();
    expect(DB::table('courier_bold_terminal')->where('bold_terminal_id', $id)->count())->toBe(0);
});

it('una tienda no nombra ni reparte los datáfonos de otra', function () {
    $e = Pedidos::armar();
    $ajeno = Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    [$otroDueno, $otraTienda] = Tiendas::conDueno();
    $suyo = Datafono::guardar($otraTienda->id, 'SERIAL-B');

    Sanctum::actingAs($otroDueno);
    $this->putJson("/v1/negocio/datafonos/{$ajeno}", ['name' => 'Mío'])->assertNotFound();
    $this->putJson('/v1/negocio/domiciliarios/'.Flota::domiId($e->domi).'/datafonos', ['datafonos' => [$suyo]])->assertNotFound();

    Sanctum::actingAs($e->dueno);
    $this->putJson('/v1/negocio/domiciliarios/'.Flota::domiId($e->domi).'/datafonos', ['datafonos' => [$suyo]])->assertStatus(422);
    expect(DB::table('courier_bold_terminal')->where('bold_terminal_id', $ajeno)->count())->toBe(1)
        ->and(DB::table('bold_terminals')->where('id', $ajeno)->value('name'))->toBe('Datáfono SERIAL-A');
});

it('sin la llave del datáfono la lista lo dice y los guardados siguen', function () {
    config(['services.bold.datafono_key' => '']);
    $e = Pedidos::armar();
    Datafono::guardar($e->negocio->id, 'SERIAL-A');

    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/negocio/datafonos')->assertOk()->assertJsonPath('configurado', false)
        ->assertJsonCount(1, 'guardados')->assertJsonPath('disponibles', [])
        ->assertJsonPath('error_de_bold', fn (?string $m) => $m !== null);
});
