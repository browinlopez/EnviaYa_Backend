<?php

declare(strict_types=1);

use App\Models\Business\Business;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// Un día con $7.000 en efectivo del mostrador: es lo que debe haber en la caja.
/** @return array{0: User, 1: Business} */
function cajaConSieteMil(): array
{
    Carbon::setTestNow(Carbon::parse('2027-01-05 18:00:00', 'America/Bogota'));
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);
    test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $arroz->product_id, 'amount' => 2]], 'forma_de_pago' => 'efectivo',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    return [$dueno, $negocio];
}

it('sin contar, el cierre no trae cuadre; al contar lo justo queda cuadrado sin pedir nota', function () {
    cajaConSieteMil();

    $c = $this->getJson('/v1/negocio/cierre-del-dia')->assertOk();
    expect($c->json('cuadre'))->toBeNull()->and($c->json('conteos'))->toBe([])
        ->and((float) $c->json('caja.debes_tener'))->toBe(7000.0);

    $this->postJson('/v1/negocio/cierre-del-dia/cuadre', ['contado' => 7000])->assertCreated()
        ->assertJsonPath('diferencia', 0)->assertJsonPath('nota', null);

    $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()
        ->assertJsonPath('cuadre.contado', 7000)->assertJsonPath('cuadre.diferencia', 0);
});

it('si falta plata pide la nota; con la nota guarda el faltante y quién contó', function () {
    [$dueno] = cajaConSieteMil();

    $this->postJson('/v1/negocio/cierre-del-dia/cuadre', ['contado' => 6500])->assertStatus(422)
        ->assertJsonValidationErrors('nota')->assertJsonPath('errors.nota.0', 'Te faltan $500. Escribe por qué.');
    expect(DB::table('cash_day_counts')->count())->toBe(0);

    $this->postJson('/v1/negocio/cierre-del-dia/cuadre', ['contado' => 6500, 'nota' => 'Di mal un vuelto'])
        ->assertCreated()->assertJsonPath('diferencia', -500)->assertJsonPath('quien', $dueno->name);
});

it('se puede volver a contar: vale el último y los anteriores quedan', function () {
    cajaConSieteMil();
    $this->postJson('/v1/negocio/cierre-del-dia/cuadre', ['contado' => 7200, 'nota' => 'Sobra, reviso'])
        ->assertCreated()->assertJsonPath('diferencia', 200);
    $this->postJson('/v1/negocio/cierre-del-dia/cuadre', ['contado' => 7000])->assertCreated();

    $c = $this->getJson('/v1/negocio/cierre-del-dia')->assertOk();
    expect($c->json('cuadre.diferencia'))->toBe(0)->and($c->json('conteos'))->toHaveCount(2)
        ->and($c->json('conteos.1.nota'))->toBe('Sobra, reviso');
});

it('rechaza un conteo negativo o vacío', function () {
    cajaConSieteMil();
    $this->postJson('/v1/negocio/cierre-del-dia/cuadre', [])->assertStatus(422)->assertJsonValidationErrors('contado');
    $this->postJson('/v1/negocio/cierre-del-dia/cuadre', ['contado' => -1])->assertStatus(422)->assertJsonValidationErrors('contado');
});

it('el Administrador ve el último cuadre de cada día con cuántas veces se contó', function () {
    [, $negocio] = cajaConSieteMil();
    $this->postJson('/v1/negocio/cierre-del-dia/cuadre', ['contado' => 6000, 'nota' => 'Faltan mil'])->assertCreated();
    $this->postJson('/v1/negocio/cierre-del-dia/cuadre', ['contado' => 6900, 'nota' => 'Faltan cien'])->assertCreated();

    Sanctum::actingAs(Personas::con(4));
    $this->getJson("/v1/admin/tiendas/{$negocio->id}/cuadres-de-caja")->assertOk()
        ->assertJsonPath('data.0.fecha', '2027-01-05')->assertJsonPath('data.0.diferencia', -100)
        ->assertJsonPath('data.0.nota', 'Faltan cien')->assertJsonPath('data.0.veces', 2);
    $this->getJson("/v1/admin/tiendas/{$negocio->id}/cuadres-de-caja?desde=2027-02-01&hasta=2027-02-28")->assertOk()
        ->assertJsonPath('data', []);
    $this->getJson("/v1/admin/tiendas/{$negocio->id}/cierre-del-dia")->assertOk()
        ->assertJsonPath('data.cuadre.contado', 6900);
});
