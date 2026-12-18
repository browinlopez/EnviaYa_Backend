<?php

declare(strict_types=1);

// Cada módulo responde su lectura con el permiso de ese módulo, y las consultas corren sobre la V3.

use App\Models\Area;
use App\Services\Reportes\LecturaDeModulos;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

it('cada módulo responde frases con tono', function () {
    Sanctum::actingAs(Personas::con(4));

    foreach (array_keys(LecturaDeModulos::MODULOS) as $modulo) {
        Cache::forget("lectura-modulo:{$modulo}");
        $r = $this->getJson("/v1/admin/lectura/{$modulo}")->assertOk();
        foreach ($r->json('lectura') as $frase) {
            expect($frase['tono'])->toBeIn(['bien', 'mal', 'ojo', 'info'])
                ->and($frase['texto'])->toBeString()->not->toBeEmpty();
        }
    }
});

it('sin el módulo no se lee su lectura', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'sst', 'nivel' => Area::NIVEL_GESTOR]));

    $this->getJson('/v1/admin/lectura/domiciliarios')->assertOk();
    $this->getJson('/v1/admin/lectura/negocios')->assertForbidden();
});
