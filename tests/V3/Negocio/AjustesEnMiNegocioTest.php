<?php

declare(strict_types=1);

use App\Services\Ajustes;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Negocios\Tiendas;

it('el panel de la tienda recibe la espera sin domiciliario y el WhatsApp de soporte que fija VeciPa\'Ya', function () {
    [$dueno] = Tiendas::conDueno();
    Ajustes::guardar(['operacion.minutos_sin_domiciliario' => 25, 'soporte.whatsapp' => '573105556677'], null);

    Sanctum::actingAs($dueno);
    $this->getJson('/v1/negocio/me')->assertOk()
        ->assertJsonPath('ajustes.minutos_sin_domiciliario', 25)
        ->assertJsonPath('soporte.whatsapp', '573105556677');
});

it('sin tocar los ajustes salen los valores por defecto', function () {
    [$dueno] = Tiendas::conDueno();

    Sanctum::actingAs($dueno);
    $me = $this->getJson('/v1/negocio/me')->assertOk();
    expect($me->json('ajustes.minutos_sin_domiciliario'))->toBe((int) Ajustes::valor('operacion.minutos_sin_domiciliario'))
        ->and($me->json('soporte.whatsapp'))->toBe((string) Ajustes::valor('soporte.whatsapp'));
});
