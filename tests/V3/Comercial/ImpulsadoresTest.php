<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\Marketing\Promoter;
use App\Services\Ajustes;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

function comoTecnologia(): void
{
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema', 'nivel' => Area::NIVEL_GESTOR]));
}

beforeEach(fn () => Ajustes::olvidar());
afterEach(fn () => Ajustes::olvidar());

it('al crear un impulsador se le genera un código único', function () {
    comoTecnologia();

    $code = $this->postJson('/v1/admin/impulsadores', ['name' => 'Ana Impulsa', 'phone' => '3001234567'])
        ->assertCreated()
        ->assertJsonPath('name', 'Ana Impulsa')
        ->json('code');

    expect($code)->toStartWith('IMP-')
        ->and(DB::table('promoters')->where('code', $code)->exists())->toBeTrue();

    $otro = $this->postJson('/v1/admin/impulsadores', ['name' => 'Beto'])->assertCreated()->json('code');
    expect($otro)->not->toBe($code);
});

it('el listado trae cada impulsador con sus descargas y su comisión', function () {
    comoTecnologia();
    Ajustes::guardar(['operacion.comision_impulsador' => 2500], null);

    $code = $this->postJson('/v1/admin/impulsadores', ['name' => 'Ana'])->json('code');
    $comprador = Personas::con(1);
    Promoter::atribuir($code, $comprador->getKey());
    Promoter::atribuir($code, $comprador->getKey());

    $this->getJson('/v1/admin/impulsadores')->assertOk()
        ->assertJsonPath('comision_por_descarga', 2500)
        ->assertJsonPath('impulsadores.0.code', $code)
        ->assertJsonPath('impulsadores.0.downloads', 2)
        ->assertJsonPath('impulsadores.0.commission', 5000);
});

it('un código inválido no atribuye nada', function () {
    $comprador = Personas::con(1);
    Promoter::atribuir('IMP-NOEXISTE', $comprador->getKey());

    expect(DB::table('promoter_downloads')->count())->toBe(0);
});
