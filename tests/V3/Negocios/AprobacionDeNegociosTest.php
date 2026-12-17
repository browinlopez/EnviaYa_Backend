<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\Business;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

function negocioDesdeLaAppV3(string $nombre = 'Tienda de la app (prueba)'): int
{
    Sanctum::actingAs(Personas::con(4));

    return (int) test()->postJson('/v1/businesses/store', [
        'name' => $nombre, 'municipality_id' => DB::table('municipalities')->value('id'), 'type' => 1,
    ])->assertCreated()->assertJsonPath('en_revision', true)->json('business.busines_id');
}

function nombresEnLaAppV3(): array
{
    return collect(test()->getJson('/v1/businesses/index?light=1')->assertOk()->json('businesses'))
        ->pluck('name')->all();
}

it('el negocio que llega por la app nace pendiente, apagado y fuera de la app de compradores', function () {
    $id = negocioDesdeLaAppV3('Pendiente Uno (prueba)');

    $fila = DB::table('businesses')->where('id', $id)->first();
    expect($fila->approval_status)->toBe('pendiente')->and($fila->is_active)->toBeFalse();

    expect(nombresEnLaAppV3())->not->toContain('Pendiente Uno (prueba)');
});

it('el que crea el panel nace aprobado y los de siempre siguen aprobados', function () {
    Sanctum::actingAs(Personas::con(4));
    $id = $this->postJson('/v1/admin/businesses', ['name' => 'Del panel (prueba)', 'type' => 1])
        ->assertCreated()->json('busines_id');

    expect(DB::table('businesses')->where('id', $id)->value('approval_status'))->toBe('aprobado')
        ->and(Tiendas::crear()->approval_status)->toBe('aprobado')
        ->and(DB::table('businesses')->where('is_active', true)->where('approval_status', '<>', 'aprobado')->count())
        ->toBe(0);
});

it('aprobar lo publica y deja quién y cuándo', function () {
    $id = negocioDesdeLaAppV3('Para aprobar (prueba)');
    $gestor = Personas::con(4, ['area' => 'sistema', 'nivel' => Area::NIVEL_GESTOR]);
    Sanctum::actingAs($gestor);

    $this->postJson("/v1/admin/businesses/{$id}/aprobar")->assertOk();

    $fila = DB::table('businesses')->where('id', $id)->first();
    expect($fila->approval_status)->toBe('aprobado')->and($fila->is_active)->toBeTrue()
        ->and((int) $fila->approval_reviewed_by)->toBe((int) $gestor->getKey())
        ->and($fila->approval_reviewed_at)->not->toBeNull();

    $this->getJson("/v1/admin/businesses/{$id}")->assertOk()
        ->assertJsonPath('approval_status', 'aprobado')
        ->assertJsonPath('approval_reviewed_by_name', $gestor->name);

    expect(nombresEnLaAppV3())->toContain('Para aprobar (prueba)');

    // Aprobar dos veces no es un éxito silencioso: el panel debe enterarse.
    $this->postJson("/v1/admin/businesses/{$id}/aprobar")->assertStatus(409);
});

it('rechazar pide motivo, lo guarda y el negocio sigue fuera de la app', function () {
    $id = negocioDesdeLaAppV3('Para rechazar (prueba)');
    Sanctum::actingAs(Personas::con(4));

    $this->postJson("/v1/admin/businesses/{$id}/rechazar", [])->assertUnprocessable();
    $this->postJson("/v1/admin/businesses/{$id}/rechazar", ['motivo' => 'RUT ilegible'])->assertOk();

    $fila = DB::table('businesses')->where('id', $id)->first();
    expect($fila->approval_status)->toBe('rechazado')->and($fila->approval_rejection_reason)->toBe('RUT ilegible')
        ->and($fila->is_active)->toBeFalse();

    // Rechazar otra vez, o un aprobado, no aplica: eso es «Desactivar».
    $this->postJson("/v1/admin/businesses/{$id}/rechazar", ['motivo' => 'otra vez'])->assertStatus(409);
    $this->postJson('/v1/admin/businesses/999999999/aprobar')->assertNotFound();
});

it('el panel no puede encender un negocio sin aprobar, y la base tampoco lo deja', function () {
    $id = negocioDesdeLaAppV3();
    Sanctum::actingAs(Personas::con(4));

    $this->putJson("/v1/admin/businesses/{$id}", ['state' => 1])->assertUnprocessable();
    expect(DB::table('businesses')->where('id', $id)->value('is_active'))->toBeFalse();

    expect(fn () => DB::transaction(fn () => DB::table('businesses')->where('id', $id)->update(['is_active' => true])))
        ->toThrow(QueryException::class);
});

it('aprobar en lote aplica los pendientes en una transacción y dice cuáles fallaron', function () {
    $a = negocioDesdeLaAppV3('Lote A (prueba)');
    $b = negocioDesdeLaAppV3('Lote B (prueba)');
    $yaAprobado = (int) Tiendas::crear()->getKey();
    Sanctum::actingAs(Personas::con(4));

    $r = $this->postJson('/v1/admin/businesses/aprobar-lote', ['ids' => [$a, $b, $yaAprobado, 999999999]])
        ->assertOk()->assertJsonPath('applied', 2);

    expect($r->json('applied_ids'))->toEqualCanonicalizing([$a, $b])
        ->and(collect($r->json('failed'))->pluck('id')->all())->toEqualCanonicalizing([$yaAprobado, 999999999])
        ->and(Business::find($a)->approval_status)->toBe('aprobado');

    $this->postJson('/v1/admin/businesses/aprobar-lote', ['ids' => []])->assertUnprocessable();
});

it('aprobar y rechazar piden gestionar negocios', function () {
    $id = negocioDesdeLaAppV3();
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema', 'nivel' => Area::NIVEL_CONSULTA]));

    $this->postJson("/v1/admin/businesses/{$id}/aprobar")->assertForbidden();
    $this->postJson("/v1/admin/businesses/{$id}/rechazar", ['motivo' => 'no'])->assertForbidden();
    $this->postJson('/v1/admin/businesses/aprobar-lote', ['ids' => [$id]])->assertForbidden();
});

it('el listado del panel trae el estado de revisión para contar las pendientes', function () {
    $id = negocioDesdeLaAppV3('Listado (prueba)');
    Sanctum::actingAs(Personas::con(4));

    $fila = collect($this->getJson('/v1/admin/businesses')->assertOk()->json())
        ->firstWhere('busines_id', $id);

    expect($fila['approval_status'])->toBe('pendiente')->and($fila['state'])->toBe(0);
});
