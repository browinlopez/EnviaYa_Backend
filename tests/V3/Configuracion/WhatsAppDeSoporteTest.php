<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// El WhatsApp de soporte vive en Ajustes y sale en la configuración pública que leen los paneles.
it('trae el número de siempre y el panel lo cambia sin desplegar', function () {
    $this->getJson('/v1/app/config')->assertOk()->assertJsonPath('support.whatsapp', '573002464966');

    Sanctum::actingAs(Personas::con(4));
    $this->putJson('/v1/admin/settings', ['soporte' => ['whatsapp' => '573109998877']])->assertOk();

    $this->getJson('/v1/app/config')->assertOk()->assertJsonPath('support.whatsapp', '573109998877');
});

it('rechaza un número sin el 57 o con espacios', function () {
    Sanctum::actingAs(Personas::con(4));
    $this->putJson('/v1/admin/settings', ['soporte' => ['whatsapp' => '300 246 4966']])->assertStatus(422);
    $this->putJson('/v1/admin/settings', ['soporte' => ['whatsapp' => '3002464966']])->assertStatus(422);
});
