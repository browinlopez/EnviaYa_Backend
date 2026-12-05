<?php

declare(strict_types=1);

use App\Services\Ajustes;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

function encenderMantenimientoDeLaApp(string $mensaje = 'Volvemos en un rato.'): void
{
    Ajustes::guardar(['app.mantenimiento' => true, 'app.mantenimiento_mensaje' => $mensaje], null);
}

beforeEach(fn () => Ajustes::olvidar());
afterEach(fn () => Ajustes::olvidar());

it('apagado, la app funciona igual', function () {
    Sanctum::actingAs(Personas::con(1));

    expect($this->getJson('/v1/product/schema?business_id=1')->status())->not->toBe(503);
});

it('encendido, la app recibe 503 con el mensaje que escribió el panel', function () {
    encenderMantenimientoDeLaApp('Estamos actualizando. Volvemos a las 3 p. m.');
    Sanctum::actingAs(Personas::con(1));

    $this->getJson('/v1/product/schema?business_id=1')
        ->assertStatus(503)
        ->assertJsonPath('message', 'Estamos actualizando. Volvemos a las 3 p. m.')
        ->assertJsonPath('maintenance', true);
});

it('el panel sigue vivo: si no, no habría cómo apagarlo', function () {
    encenderMantenimientoDeLaApp();
    Sanctum::actingAs(Personas::con(4));

    $this->getJson('/v1/admin/settings')->assertOk();
    $this->putJson('/v1/admin/settings', ['app' => ['mantenimiento' => false]])->assertOk();

    Ajustes::olvidar();
    expect(Ajustes::valor('app.mantenimiento'))->toBeFalse();
});

it('el personal del equipo sigue usando lo que el panel pide fuera de /admin', function () {
    encenderMantenimientoDeLaApp();
    Sanctum::actingAs(Personas::con(4));

    expect($this->getJson('/v1/product/schema?business_id=1')->status())->not->toBe(503);
});

it('los avisos de la pasarela de pago pasan igual', function () {
    encenderMantenimientoDeLaApp();

    // Un 503 al webhook pierde la confirmación de un pago que el cliente ya hizo.
    expect($this->postJson('/v1/webhooks/bold', [])->status())->not->toBe(503);
});

it('preguntar qué pasa nunca se bloquea', function () {
    encenderMantenimientoDeLaApp('En mantenimiento.');

    $this->getJson('/v1/app/config')
        ->assertOk()
        ->assertJsonPath('maintenance.active', true)
        ->assertJsonPath('maintenance.message', 'En mantenimiento.');
});

it('iniciar sesión sigue disponible', function () {
    encenderMantenimientoDeLaApp();

    $r = $this->postJson('/v1/login', ['email' => 'nadie@vecipaya.test', 'password' => 'x']);

    expect($r->status())->not->toBe(503);
});

it('la app pregunta por su plataforma y le contestan de la suya', function () {
    Ajustes::guardar(['app.version_minima_android' => '2.4.0', 'app.version_minima_ios' => '2.5.1'], null);

    $this->getJson('/v1/app/config?platform=android')->assertOk()->assertJsonPath('version.minimum', '2.4.0');
    $this->getJson('/v1/app/config?platform=ios')->assertOk()->assertJsonPath('version.minimum', '2.5.1');

    $r = $this->getJson('/v1/app/config')->assertOk();
    expect($r->json('version.minimum'))->toBeNull()
        ->and($r->json('version.minimum_android'))->toBe('2.4.0')
        ->and($r->json('version.minimum_ios'))->toBe('2.5.1');
});

it('publica la última versión de cada tienda para invitar a actualizar', function () {
    Ajustes::guardar(['app.version_tienda_android' => '1.0.13', 'app.version_tienda_ios' => '1.0.14'], null);

    $this->getJson('/v1/app/config?platform=android')->assertOk()->assertJsonPath('version.latest', '1.0.13');
    $this->getJson('/v1/app/config?platform=ios')->assertOk()->assertJsonPath('version.latest', '1.0.14');

    $r = $this->getJson('/v1/app/config')->assertOk();
    expect($r->json('version.latest'))->toBeNull()
        ->and($r->json('version.latest_android'))->toBe('1.0.13')
        ->and($r->json('version.latest_ios'))->toBe('1.0.14');
});

it('sin nada en el panel, la última versión sale del .env', function () {
    config(['services.version_tienda.android' => '1.0.20']);
    Ajustes::olvidar();

    $this->getJson('/v1/app/config')->assertOk()->assertJsonPath('version.latest_android', '1.0.20');
});

it('rechaza una última versión que no es una versión', function () {
    Sanctum::actingAs(Personas::con(4));

    $this->putJson('/v1/admin/settings', ['app' => ['version_tienda_android' => 'v1.0.13']])->assertStatus(422);
});

it('rechaza una versión mínima que no es una versión', function () {
    Sanctum::actingAs(Personas::con(4));

    $this->putJson('/v1/admin/settings', ['app' => ['version_minima_android' => 'la última']])->assertStatus(422);
    $this->putJson('/v1/admin/settings', ['app' => ['version_minima_android' => '2.4.0']])->assertOk();

    Ajustes::olvidar();
    expect(Ajustes::valor('app.version_minima_android'))->toBe('2.4.0');
});
