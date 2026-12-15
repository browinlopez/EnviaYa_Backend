<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\User;
use App\Services\Ajustes;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

function quienAjustaLaPlataforma(string $area = 'sistema', string $nivel = Area::NIVEL_GESTOR): User
{
    $persona = Personas::con(4, ['area' => $area, 'nivel' => $nivel]);
    Sanctum::actingAs($persona);

    return $persona;
}

beforeEach(fn () => Ajustes::olvidar());
afterEach(fn () => Ajustes::olvidar());

it('sin fila en la tabla cada ajuste vale su valor por defecto', function () {
    expect(Ajustes::valor('operacion.reparto_domiciliario'))->toBe((float) config('services.domiciliary_share', 0.25))
        ->and(Ajustes::valor('operacion.entregas_simultaneas'))->toBe((int) config('services.max_active_deliveries', 3))
        ->and(Ajustes::valor('app.mantenimiento'))->toBeFalse();
});

it('lo que se guarda desde el panel se lee con su tipo, no como texto', function () {
    quienAjustaLaPlataforma();

    $this->putJson('/v1/admin/settings', [
        'operacion' => ['entregas_simultaneas' => 5, 'reparto_domiciliario' => 0.3],
        'app' => ['mantenimiento' => true],
    ])->assertOk();
    Ajustes::olvidar();

    expect(Ajustes::valor('operacion.entregas_simultaneas'))->toBe(5)
        ->and(Ajustes::valor('operacion.reparto_domiciliario'))->toBe(0.3)
        ->and(Ajustes::valor('app.mantenimiento'))->toBeTrue();
});

it('rechaza un reparto de más del 100 % y un tope negativo de entregas', function () {
    quienAjustaLaPlataforma();
    $antes = Ajustes::valor('operacion.entregas_simultaneas');

    $this->putJson('/v1/admin/settings', ['operacion' => ['reparto_domiciliario' => 1.4]])->assertStatus(422);
    $this->putJson('/v1/admin/settings', ['operacion' => ['entregas_simultaneas' => -1]])->assertStatus(422);

    Ajustes::olvidar();
    expect(Ajustes::valor('operacion.entregas_simultaneas'))->toBe($antes)
        ->and(DB::table('platform_settings')->count())->toBe(0);
});

it('acepta cero en entregas y promociones como sin límite', function () {
    quienAjustaLaPlataforma();

    $this->putJson('/v1/admin/settings', [
        'operacion' => ['entregas_simultaneas' => 0, 'promociones_por_dia' => 0],
    ])->assertOk();

    Ajustes::olvidar();
    expect(Ajustes::valor('operacion.entregas_simultaneas'))->toBe(0)
        ->and(Ajustes::valor('operacion.promociones_por_dia'))->toBe(0);
});

it('una clave inventada no se guarda', function () {
    quienAjustaLaPlataforma();

    $this->putJson('/v1/admin/settings', ['operacion' => ['lo_que_sea' => 99]])
        ->assertOk()
        ->assertJsonPath('message', 'No había nada que cambiar.');

    expect(DB::table('platform_settings')->count())->toBe(0);
});

it('queda quién lo cambió y el panel lo muestra en la auditoría', function () {
    $yo = quienAjustaLaPlataforma();

    $this->putJson('/v1/admin/settings', ['operacion' => ['horas_estancado' => 12]])->assertOk();

    expect((int) DB::table('platform_settings')->where('key', 'operacion.horas_estancado')->value('updated_by'))
        ->toBe((int) $yo->getKey());

    $r = $this->getJson('/v1/admin/settings')->assertOk();
    expect($r->json('audit.0.key'))->toBe('operacion.horas_estancado')
        ->and($r->json('audit.0.author'))->toBe($yo->name);
});

it('mandar el valor que ya tenía no ensucia la auditoría', function () {
    quienAjustaLaPlataforma();

    $this->putJson('/v1/admin/settings', [
        'operacion' => ['entregas_simultaneas' => Ajustes::valor('operacion.entregas_simultaneas')],
    ])->assertOk()->assertJsonPath('changes', []);

    expect(DB::table('platform_settings')->count())->toBe(0);
});

it('se puede volver al valor de fábrica', function () {
    quienAjustaLaPlataforma();
    $fabrica = Ajustes::valor('operacion.entregas_simultaneas');

    $this->putJson('/v1/admin/settings', ['operacion' => ['entregas_simultaneas' => 9]])->assertOk();
    Ajustes::olvidar();
    expect(Ajustes::valor('operacion.entregas_simultaneas'))->toBe(9);

    $this->putJson('/v1/admin/settings/restablecer', ['key' => 'operacion.entregas_simultaneas'])->assertOk();

    Ajustes::olvidar();
    expect(Ajustes::valor('operacion.entregas_simultaneas'))->toBe($fabrica)
        ->and(DB::table('platform_settings')->where('key', 'operacion.entregas_simultaneas')->exists())->toBeFalse();
});

it('quien solo consulta los ve y no los cambia', function () {
    quienAjustaLaPlataforma('sistema', Area::NIVEL_CONSULTA);

    $this->getJson('/v1/admin/settings')->assertOk();
    $this->putJson('/v1/admin/settings', ['app' => ['mantenimiento' => true]])->assertForbidden();
    $this->putJson('/v1/admin/settings/restablecer', ['key' => 'app.mantenimiento'])->assertForbidden();

    Ajustes::olvidar();
    expect(Ajustes::valor('app.mantenimiento'))->toBeFalse();
});

it('un área ajena no los alcanza', function () {
    quienAjustaLaPlataforma('marketing');

    $this->getJson('/v1/admin/settings')->assertForbidden();
});

it('la pantalla recibe el catálogo con etiqueta, ayuda y tipo, no solo los valores', function () {
    quienAjustaLaPlataforma();

    $r = $this->getJson('/v1/admin/settings')->assertOk();

    expect($r->json('groups.0.key'))->toBe('operacion')
        ->and($r->json('groups.0.settings.0.label'))->not->toBeEmpty()
        ->and($r->json('groups.0.settings.0.help'))->not->toBeEmpty()
        ->and($r->json('groups.0.settings.0.type'))->toBe('porcentaje');
});
