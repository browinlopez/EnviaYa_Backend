<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// Borrado suave: eliminar un área la apaga y la marca, pero la fila y sus permisos se quedan.

it('eliminar un área la marca, la saca de la lista y no deja asignarla', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema']));
    $id = (int) $this->postJson('/v1/admin/areas', [
        'name' => 'Área que se va', 'permissions' => ['panel' => ['view' => true]],
    ])->assertSuccessful()->json('id');

    $this->deleteJson("/v1/admin/areas/{$id}")->assertOk();

    $fila = DB::table('areas')->where('id', $id)->first();
    expect($fila)->not->toBeNull()
        ->and($fila->deleted_at)->not->toBeNull()
        ->and((int) $fila->status)->toBe(0)
        ->and(DB::table('area_modules')->where('area_id', $id)->exists())->toBeTrue();

    $ids = collect($this->getJson('/v1/admin/areas')->assertOk()->json('areas'))->pluck('id')->all();
    expect($ids)->not->toContain($id);

    $gestor = Personas::con(4, ['area' => 'calidad']);
    $this->putJson("/v1/admin/areas-members/{$gestor->getKey()}", ['area_id' => $id])
        ->assertUnprocessable();
});
