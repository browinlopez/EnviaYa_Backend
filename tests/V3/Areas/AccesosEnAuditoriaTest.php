<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// Repartir accesos es la llave de todo: tiene que verse en Auditoría quién lo hizo.

beforeEach(fn () => config(['audit.console' => true]));

function rastroDe(string $tipo, int $id, string $evento): ?object
{
    return DB::table('audit.audits_panel')->where('auditable_type', $tipo)->where('auditable_id', $id)
        ->where('event', $evento)->orderByDesc('id')->first();
}

it('cambiar el área y el nivel de un gestor queda en Auditoría con antes y después', function () {
    $admin = Personas::con(4, ['area' => 'sistema']);
    $gestor = Personas::con(4, ['area' => 'calidad']);
    $marketing = (int) DB::table('areas')->where('code', 'marketing')->value('id');
    Sanctum::actingAs($admin);

    $this->putJson("/v1/admin/areas-members/{$gestor->getKey()}", [
        'area_id' => $marketing, 'access_level' => Area::NIVEL_CONSULTA,
    ])->assertOk();

    $fila = rastroDe(User::class, $gestor->getKey(), 'acceso_cambiado');
    expect($fila)->not->toBeNull()->and((int) $fila->user_id)->toBe($admin->getKey())
        ->and(json_decode($fila->old_values, true))->toBe(['area' => 'Calidad', 'nivel' => 'gestor'])
        ->and(json_decode($fila->new_values, true))->toBe(['area' => 'Marketing', 'nivel' => 'consulta']);
});

it('cambiar la matriz de un área anota solo los módulos que cambiaron', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema']));
    $id = (int) $this->postJson('/v1/admin/areas', [
        'name' => 'Área de prueba', 'permissions' => ['panel' => ['view' => true]],
    ])->assertCreated()->json('id');

    $this->putJson("/v1/admin/areas/{$id}", ['permissions' => [
        'panel' => ['view' => true], 'pqrs' => ['view' => true, 'manage' => true],
    ]])->assertOk();

    $fila = rastroDe(Area::class, $id, 'permisos_cambiados');
    expect(json_decode($fila->old_values, true))->toBe(['pqrs' => 'nada'])
        ->and(json_decode($fila->new_values, true))->toBe(['pqrs' => 'gestionar'])
        ->and(rastroDe(Area::class, $id, 'created'))->not->toBeNull();

    // Renombrar el área también queda, por el modelo auditable.
    $this->putJson("/v1/admin/areas/{$id}", ['name' => 'Otra'])->assertOk();
    expect(rastroDe(Area::class, $id, 'updated'))->not->toBeNull();
});

it('Auditoría filtra el historial de un registro por tipo y número', function () {
    $admin = Personas::con(4, ['area' => 'sistema']);
    $gestor = Personas::con(4, ['area' => 'calidad']);
    $otro = Personas::con(4, ['area' => 'calidad']);
    Sanctum::actingAs($admin);
    $marketing = (int) DB::table('areas')->where('code', 'marketing')->value('id');
    $this->putJson("/v1/admin/areas-members/{$gestor->getKey()}", ['area_id' => $marketing])->assertOk();
    $this->putJson("/v1/admin/areas-members/{$otro->getKey()}", ['area_id' => $marketing])->assertOk();

    $r = $this->getJson("/v1/admin/audits?page=1&tipo=User&registro={$gestor->getKey()}")->assertOk();
    $filas = collect($r->json('data'));

    expect($filas)->not->toBeEmpty()
        ->and($filas->pluck('auditable_id')->unique()->all())->toBe([$gestor->getKey()])
        ->and($filas->pluck('event'))->toContain('acceso_cambiado');

    $this->getJson("/v1/admin/audits?page=1&tipo=Pqrs&registro={$gestor->getKey()}")->assertOk()
        ->assertJsonCount(0, 'data');
});
