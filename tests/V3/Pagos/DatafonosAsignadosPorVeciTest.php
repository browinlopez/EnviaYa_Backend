<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\Payment\BoldTerminal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Datafono;
use Tests\V3\Ventas\Pedidos;

beforeEach(function () {
    Datafono::falso();
    config(['audit.console' => true]);
});

// Alguien del equipo con un área propia: sin módulos, o que ve las tiendas sin gestionarlas.
function delEquipoConTiendas(bool $ver): void
{
    $area = Area::create(['code' => $ver ? 'dat_ver' : 'dat_nada', 'name' => 'Área de prueba', 'state' => 1]);
    $area->guardarPermisos($ver ? ['negocios' => ['view' => true, 'manage' => false]] : []);
    Sanctum::actingAs(Personas::con(4, ['area' => $area->code]));
}

function rastroDelDatafono(int $id, string $evento): ?object
{
    return DB::table('audit.audits_panel')->where('auditable_type', BoldTerminal::class)->where('auditable_id', $id)
        ->where('event', $evento)->first();
}

it('el Administrador ve los datáfonos de la cuenta de Bold y a qué tienda está cada uno', function () {
    $e = Pedidos::armar();
    Datafono::guardar($e->negocio->id, 'SERIAL-B');

    Sanctum::actingAs(Personas::con(4));
    $this->getJson('/v1/admin/datafonos')->assertOk()
        ->assertJsonPath('configurado', true)->assertJsonPath('error_de_bold', null)->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0', ['model' => 'N86', 'serial' => 'SERIAL-A', 'name' => 'Smart Pro A', 'status' => 'BINDED',
            'asignado_a' => null])
        ->assertJsonPath('data.1.asignado_a', ['business_id' => $e->negocio->id, 'nombre' => $e->negocio->name]);
});

it('sin la llave de Bold el Administrador ve el aviso y no puede asignar', function () {
    config(['services.bold.datafono_key' => '']);
    $e = Pedidos::armar();

    Sanctum::actingAs(Personas::con(4));
    $this->getJson('/v1/admin/datafonos')->assertOk()->assertJsonPath('configurado', false)->assertJsonPath('data', [])
        ->assertJsonPath('error_de_bold', fn (?string $m) => $m !== null);
    $this->postJson("/v1/admin/businesses/{$e->negocio->id}/datafonos", ['serial' => 'SERIAL-A'])->assertStatus(422)
        ->assertJsonPath('message', 'Falta la llave del datáfono de Bold.');
});

it('asigna un datáfono de la cuenta a una tienda, con el modelo de Bold y su nombre, y queda en Auditoría', function () {
    $e = Pedidos::armar();

    Sanctum::actingAs(Personas::con(4));
    $id = (int) $this->postJson("/v1/admin/businesses/{$e->negocio->id}/datafonos", ['serial' => 'SERIAL-C', 'name' => 'Caja 1'])
        ->assertCreated()->assertJsonPath('data.model', 'N910')->assertJsonPath('data.name', 'Caja 1')
        ->assertJsonPath('data.domiciliarios', [])->json('data.id');
    // Repetirlo en la misma tienda no crea otro: a lo sumo le cambia el nombre.
    $this->postJson("/v1/admin/businesses/{$e->negocio->id}/datafonos", ['serial' => 'SERIAL-C', 'name' => 'Caja 2'])
        ->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.name', 'Caja 2');
    // Sin nombre toma el que tiene en Bold.
    $this->postJson("/v1/admin/businesses/{$e->negocio->id}/datafonos", ['serial' => 'SERIAL-A'])
        ->assertCreated()->assertJsonPath('data.name', 'Smart Pro A');

    $this->postJson("/v1/admin/businesses/{$e->negocio->id}/datafonos", ['serial' => 'NO-EXISTE'])->assertStatus(422)
        ->assertJsonPath('message', fn (string $m) => str_contains($m, 'Bold no tiene ese datáfono'));
    $this->postJson("/v1/admin/businesses/{$e->negocio->id}/datafonos", [])->assertStatus(422)->assertJsonValidationErrors('serial');
    $this->postJson('/v1/admin/businesses/999999/datafonos', ['serial' => 'SERIAL-B'])->assertNotFound();

    expect(rastroDelDatafono($id, 'asignado_a_la_tienda'))->not->toBeNull()
        ->and(DB::table('bold_terminals')->where('business_id', $e->negocio->id)->count())->toBe(2);

    // La tienda lo ve y ya lo puede repartir.
    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/negocio/datafonos')->assertOk()->assertJsonCount(2, 'guardados');
});

it('un datáfono es de una sola tienda: en otra responde con el nombre de la que lo tiene', function () {
    $e = Pedidos::armar();
    Datafono::guardar($e->negocio->id, 'SERIAL-A');
    [, $otra] = Tiendas::conDueno();

    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/businesses/{$otra->id}/datafonos", ['serial' => 'SERIAL-A'])->assertStatus(422)
        ->assertJsonPath('message', "Ese datáfono ya está asignado a {$e->negocio->name}. Quítaselo primero.");
    expect(DB::table('bold_terminals')->where('serial', 'SERIAL-A')->count())->toBe(1);

    // La base lo frena aunque alguien se salte el servicio.
    expect(fn () => DB::transaction(fn () => Datafono::guardar($otra->id, 'SERIAL-A')))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('quitarlo lo marca sin borrarlo, lo suelta de los domiciliarios y el serial queda libre para otra tienda', function () {
    $e = Pedidos::armar();
    $id = Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi, Flota::otroDomi($e->negocio));
    [, $otra] = Tiendas::conDueno();

    Sanctum::actingAs(Personas::con(4));
    // Por la URL de otra tienda no se alcanza.
    $this->deleteJson("/v1/admin/businesses/{$otra->id}/datafonos/{$id}")->assertNotFound();
    $this->deleteJson("/v1/admin/businesses/{$e->negocio->id}/datafonos/{$id}")->assertOk();

    expect(DB::table('bold_terminals')->where('id', $id)->value('deleted_at'))->not->toBeNull()
        ->and(DB::table('courier_bold_terminal')->where('bold_terminal_id', $id)->count())->toBe(0)
        ->and(json_decode((string) rastroDelDatafono($id, 'quitado_de_la_tienda')?->old_values, true))
        ->toMatchArray(['business_id' => $e->negocio->id, 'serial' => 'SERIAL-A']);
    $this->getJson("/v1/admin/businesses/{$e->negocio->id}/datafonos")->assertOk()->assertJsonPath('data', []);
    $this->getJson('/v1/admin/domiciliaries/'.Flota::domiId($e->domi).'/datafonos')->assertOk()->assertJsonPath('data', []);
    $this->getJson('/v1/admin/datafonos')->assertOk()->assertJsonPath('data.0.asignado_a', null);
    $this->deleteJson("/v1/admin/businesses/{$e->negocio->id}/datafonos/{$id}")->assertNotFound();

    $this->postJson("/v1/admin/businesses/{$otra->id}/datafonos", ['serial' => 'SERIAL-A'])->assertCreated();
    expect(DB::table('bold_terminals')->where('serial', 'SERIAL-A')->count())->toBe(2);
});

it('no se quita un datáfono con un cobro pendiente', function () {
    $e = Pedidos::armar();
    $datafono = Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    $id = Datafono::enCamino($e);
    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertCreated();

    Sanctum::actingAs(Personas::con(4));
    $this->deleteJson("/v1/admin/businesses/{$e->negocio->id}/datafonos/{$datafono}")->assertStatus(422)
        ->assertJsonPath('message', fn (string $m) => str_contains($m, 'cobro pendiente'));
    expect(DB::table('bold_terminals')->where('id', $datafono)->value('deleted_at'))->toBeNull()
        ->and(DB::table('courier_bold_terminal')->where('bold_terminal_id', $datafono)->count())->toBe(1);

    // Pagado el pedido, ya se puede quitar.
    Datafono::avisar(Datafono::aviso(Datafono::referencia($id)))->assertOk();
    $this->deleteJson("/v1/admin/businesses/{$e->negocio->id}/datafonos/{$datafono}")->assertOk();
});

it('ver los datáfonos pide ver las tiendas; asignarlos y quitarlos, gestionarlas', function () {
    $e = Pedidos::armar();
    $id = Datafono::guardar($e->negocio->id, 'SERIAL-A');

    delEquipoConTiendas(true);
    $this->getJson('/v1/admin/datafonos')->assertOk();
    $this->getJson("/v1/admin/businesses/{$e->negocio->id}/datafonos")->assertOk();
    $this->postJson("/v1/admin/businesses/{$e->negocio->id}/datafonos", ['serial' => 'SERIAL-B'])->assertForbidden();
    $this->deleteJson("/v1/admin/businesses/{$e->negocio->id}/datafonos/{$id}")->assertForbidden();

    delEquipoConTiendas(false);
    $this->getJson('/v1/admin/datafonos')->assertForbidden();

    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/admin/datafonos')->assertForbidden();
    $this->postJson("/v1/admin/businesses/{$e->negocio->id}/datafonos", ['serial' => 'SERIAL-B'])->assertForbidden();
    expect(DB::table('bold_terminals')->where('id', $id)->value('deleted_at'))->toBeNull();
});
