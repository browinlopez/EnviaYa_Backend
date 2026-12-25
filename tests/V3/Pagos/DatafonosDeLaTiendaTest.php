<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Datafono;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Datafono::falso());

it('la tienda ve los datáfonos de Bold, guarda uno con el modelo de Bold y le dice quién lo lleva', function () {
    $e = Pedidos::armar();
    $otro = Flota::otroDomi($e->negocio);

    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/negocio/datafonos')->assertOk()
        ->assertJsonPath('configurado', true)->assertJsonPath('error_de_bold', null)
        ->assertJsonPath('guardados', [])->assertJsonCount(3, 'disponibles')
        ->assertJsonPath('disponibles.0', ['model' => 'N86', 'serial' => 'SERIAL-A', 'name' => 'Smart Pro A', 'status' => 'BINDED', 'guardado' => false]);

    $id = (int) $this->postJson('/v1/negocio/datafonos', ['serial' => 'SERIAL-C', 'name' => 'El de la moto'])->assertCreated()
        ->assertJsonPath('model', 'N910')->assertJsonPath('name', 'El de la moto')->json('id');
    // Guardarlo otra vez solo le cambia el nombre.
    $this->postJson('/v1/negocio/datafonos', ['serial' => 'SERIAL-C'])->assertOk()->assertJsonPath('id', $id);
    $this->postJson('/v1/negocio/datafonos', ['serial' => 'NO-EXISTE'])->assertStatus(422);

    // Uno para dos domiciliarios.
    foreach ([$e->domi, $otro] as $domi) {
        $this->putJson('/v1/negocio/domiciliarios/'.Flota::domiId($domi).'/datafonos', ['datafonos' => [$id]])->assertOk()
            ->assertJsonPath('datafonos.0.id', $id);
    }
    $this->getJson('/v1/negocio/datafonos')->assertOk()->assertJsonCount(2, 'guardados.0.domiciliarios')
        ->assertJsonPath('disponibles.2.guardado', true);

    // Lista vacía: ya no lleva ninguno.
    $this->putJson('/v1/negocio/domiciliarios/'.Flota::domiId($otro).'/datafonos', ['datafonos' => []])->assertOk();
    expect(DB::table('courier_bold_terminal')->where('bold_terminal_id', $id)->count())->toBe(1);

    $this->deleteJson("/v1/negocio/datafonos/{$id}")->assertOk();
    expect(DB::table('bold_terminals')->where('id', $id)->exists())->toBeFalse()
        ->and(DB::table('courier_bold_terminal')->where('bold_terminal_id', $id)->count())->toBe(0);
});

it('una tienda no toca los datáfonos ni los domiciliarios de otra', function () {
    $e = Pedidos::armar();
    $ajeno = Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    [$otroDueno, $otraTienda] = Tiendas::conDueno();
    $suyo = Datafono::guardar($otraTienda->id, 'SERIAL-B');

    Sanctum::actingAs($otroDueno);
    $lista = $this->getJson('/v1/negocio/datafonos')->assertOk();
    expect(collect($lista->json('disponibles'))->pluck('serial')->all())->not->toContain('SERIAL-A');
    $this->postJson('/v1/negocio/datafonos', ['serial' => 'SERIAL-A'])->assertStatus(422);
    $this->deleteJson("/v1/negocio/datafonos/{$ajeno}")->assertNotFound();
    $this->putJson('/v1/negocio/domiciliarios/'.Flota::domiId($e->domi).'/datafonos', ['datafonos' => [$suyo]])->assertNotFound();

    Sanctum::actingAs($e->dueno);
    $this->putJson('/v1/negocio/domiciliarios/'.Flota::domiId($e->domi).'/datafonos', ['datafonos' => [$suyo]])->assertStatus(422);
    expect(DB::table('courier_bold_terminal')->where('bold_terminal_id', $ajeno)->count())->toBe(1);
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
