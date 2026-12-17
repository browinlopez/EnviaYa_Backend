<?php

declare(strict_types=1);

use App\Models\Area;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

function falloV3(string $mensaje, ?string $pantalla = 'Carrito'): int
{
    return (int) DB::table('client_errors')->insertGetId([
        'platform' => 'android', 'app_version' => '1.4.0', 'screen' => $pantalla,
        'message' => $mensaje, 'stack_trace' => 'at Carrito', 'created_at' => now(),
    ]);
}

function novedadV3(): int
{
    $e = Pedidos::armar();
    $pedido = Flota::despachado($e, unidades: 1);
    Flota::como($e->domi);
    test()->postJson("/v1/domiciliaries/orders/{$pedido}/novedad", ['motivo' => 'no_contesta'])->assertCreated();

    return (int) DB::table('delivery_issues')->where('sale_id', $pedido)->value('id');
}

it('los fallos de hoy quedan abiertos y se resuelven por filas con nota y autor', function () {
    $a = falloV3('TypeError: x is undefined (prueba)');
    $gestor = Personas::con(4, ['area' => 'sistema', 'nivel' => Area::NIVEL_GESTOR]);
    Sanctum::actingAs($gestor);

    expect(DB::table('client_errors')->where('id', $a)->value('status'))->toBe('abierto');

    $this->postJson('/v1/admin/fallos/marcar', ['estado' => 'resuelto', 'nota' => 'Arreglado en 1.4.1', 'ids' => [$a]])
        ->assertOk()->assertJsonPath('applied', 1);

    $fila = collect($this->getJson('/v1/admin/fallos?estado=resuelto')->assertOk()->json('data'))->firstWhere('id', $a);
    expect($fila['estado'])->toBe('resuelto')->and($fila['nota'])->toBe('Arreglado en 1.4.1')
        ->and($fila['estado_por'])->toBe($gestor->name);

    expect(collect($this->getJson('/v1/admin/fallos?estado=abierto')->json('data'))->firstWhere('id', $a))->toBeNull();
});

it('ignorar pide nota y se puede marcar el grupo entero, también sin pantalla', function () {
    $mensaje = 'Network request failed (prueba)';
    $ids = [falloV3($mensaje), falloV3($mensaje)];
    $sinPantalla = falloV3($mensaje, null);
    Sanctum::actingAs(Personas::con(4));

    $this->postJson('/v1/admin/fallos/marcar', ['estado' => 'ignorado', 'ids' => $ids])->assertUnprocessable();

    $this->postJson('/v1/admin/fallos/marcar', [
        'estado' => 'ignorado', 'nota' => 'Es la red del cliente', 'mensaje' => $mensaje, 'pantalla' => 'Carrito',
    ])->assertOk()->assertJsonPath('applied', 2);
    expect(DB::table('client_errors')->where('id', $sinPantalla)->value('status'))->toBe('abierto');

    $this->postJson('/v1/admin/fallos/marcar', [
        'estado' => 'ignorado', 'nota' => 'Igual', 'mensaje' => $mensaje, 'pantalla' => null,
    ])->assertOk()->assertJsonPath('applied', 1);

    $grupo = collect($this->getJson('/v1/admin/fallos/resumen')->assertOk()->json('grupos'))
        ->firstWhere('pantalla', 'Carrito');
    expect((int) $grupo['abiertos'])->toBe(0);
    expect(collect($this->getJson('/v1/admin/fallos/resumen?estado=abierto')->json('grupos'))
        ->where('mensaje', $mensaje)->all())->toBe([]);

    // Si vuelve a pasar, la fila nueva nace abierta y el grupo reaparece.
    falloV3($mensaje);
    expect((int) collect($this->getJson('/v1/admin/fallos/resumen?estado=abierto')->json('grupos'))
        ->firstWhere('mensaje', $mensaje)['abiertos'])->toBe(1);

    // Reabrir limpia la nota y el autor.
    $this->postJson('/v1/admin/fallos/marcar', ['estado' => 'abierto', 'ids' => [$ids[0]]])->assertOk();
    expect(DB::table('client_errors')->where('id', $ids[0])->value('status_note'))->toBeNull();
});

it('marcar fallos pide gestionar el módulo', function () {
    $a = falloV3('Otro (prueba)');
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema', 'nivel' => Area::NIVEL_CONSULTA]));

    $this->postJson('/v1/admin/fallos/marcar', ['estado' => 'resuelto', 'ids' => [$a]])->assertForbidden();
});

it('la novedad se marca gestionada con nota, una sola vez, y se filtra', function () {
    $id = novedadV3();
    $gestor = Personas::con(4);
    Sanctum::actingAs($gestor);

    $this->postJson("/v1/admin/delivery-issues/{$id}/gestionar", [])->assertUnprocessable();
    $this->postJson("/v1/admin/delivery-issues/{$id}/gestionar", ['nota' => 'Se llamó al cliente'])->assertOk();
    $this->postJson("/v1/admin/delivery-issues/{$id}/gestionar", ['nota' => 'Otra vez'])->assertStatus(409);
    $this->postJson('/v1/admin/delivery-issues/999999999/gestionar', ['nota' => 'Nada'])->assertNotFound();

    $fila = collect($this->getJson('/v1/admin/delivery-issues?gestion=gestionadas')->assertOk()->json('data'))
        ->firstWhere('id', $id);
    expect($fila['handled_note'])->toBe('Se llamó al cliente')->and($fila['handled_by_name'])->toBe($gestor->name);

    expect(collect($this->getJson('/v1/admin/delivery-issues?gestion=pendientes')->json('data'))->firstWhere('id', $id))
        ->toBeNull();
    $this->getJson('/v1/admin/delivery-issues?gestion=inventado')->assertUnprocessable();
});

it('gestionar una novedad pide gestionar órdenes', function () {
    $id = novedadV3();
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema', 'nivel' => Area::NIVEL_CONSULTA]));

    $this->postJson("/v1/admin/delivery-issues/{$id}/gestionar", ['nota' => 'Hecho'])->assertForbidden();
});
