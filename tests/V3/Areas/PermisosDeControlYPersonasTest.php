<?php

declare(strict_types=1);

use App\Models\Area;
use App\Services\Ajustes;
use App\Support\AreasSemilla;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// Lo que el dueño decidió sobre metas, referidos, cupones e inactivos, área por área.

it('Gerencia fija las metas del mes sin abrir Ajustes', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'gerencia']));

    $this->getJson('/v1/admin/settings')->assertForbidden();
    $this->getJson('/v1/admin/ajustes-del-area/metas')->assertOk()
        ->assertJsonPath('settings.0.key', 'metas.pedidos_mes');

    $this->putJson('/v1/admin/ajustes-del-area/metas', ['metas' => ['pedidos_mes' => 1200]])->assertOk();
    expect(Ajustes::valor('metas.pedidos_mes'))->toBe(1200);

    // Lo que no es de su grupo no se guarda aunque venga en el cuerpo.
    $antes = Ajustes::valor('operacion.comision_impulsador');
    $this->putJson('/v1/admin/ajustes-del-area/metas', ['operacion' => ['comision_impulsador' => 1]])->assertOk();
    expect(Ajustes::valor('operacion.comision_impulsador'))->toBe($antes);

    $this->putJson('/v1/admin/ajustes-del-area/metas', ['metas' => ['pedidos_mes' => -3]])->assertStatus(422);
});

it('quien solo consulta en Gerencia ve las metas pero no las cambia', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'gerencia', 'nivel' => Area::NIVEL_CONSULTA]));

    $this->getJson('/v1/admin/ajustes-del-area/metas')->assertOk();
    $this->putJson('/v1/admin/ajustes-del-area/metas', ['metas' => ['pedidos_mes' => 5]])->assertForbidden();
});

it('Comercial enciende los referidos y ajusta la comisión del impulsador; Marketing no', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'comercial']));

    $this->putJson('/v1/admin/ajustes-del-area/referidos', ['operacion' => ['referidos_activo' => true]])->assertOk();
    $this->putJson('/v1/admin/ajustes-del-area/impulsadores', ['operacion' => ['comision_impulsador' => 3000]])
        ->assertOk();

    expect(Ajustes::valor('operacion.referidos_activo'))->toBeTrue()
        ->and(Ajustes::valor('operacion.comision_impulsador'))->toBe(3000);

    Sanctum::actingAs(Personas::con(4, ['area' => 'marketing']));
    $this->getJson('/v1/admin/ajustes-del-area/referidos')->assertOk();
    $this->putJson('/v1/admin/ajustes-del-area/referidos', ['operacion' => ['referidos_activo' => false]])
        ->assertForbidden();
    $this->getJson('/v1/admin/ajustes-del-area/impulsadores')->assertForbidden();
});

it('Comercial crea cupones y Marketing ve los inactivos y los referidos', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'comercial']));
    $this->getJson('/v1/admin/marketing/coupons?page=1')->assertOk();

    Sanctum::actingAs(Personas::con(4, ['area' => 'marketing']));
    $this->getJson('/v1/admin/comercial/inactivos/cupones')->assertOk();
    $this->getJson('/v1/admin/marketing/referidos')->assertOk();
});

it('la semilla y la migración dicen lo mismo', function () {
    $semilla = AreasSemilla::definiciones();
    $migracion = (new ReflectionClassConstant(
        require database_path('migrations_v3/2026_12_31_500100_permisos_de_control_y_personas.php'), 'CONCEDER',
    ))->getValue();

    foreach ($migracion as $area => $permisos) {
        foreach ($permisos as $modulo => $gestiona) {
            expect($semilla[$area][$gestiona ? 'gestionar' : 'ver'])->toContain($modulo);

            $fila = DB::table('area_modules as m')->join('areas as a', 'a.id', '=', 'm.area_id')
                ->where('a.code', $area)->where('m.module', $modulo)->first(['m.can_view', 'm.can_manage']);
            expect((bool) $fila->can_view)->toBeTrue()->and((bool) $fila->can_manage)->toBe($gestiona);
        }
    }
});
