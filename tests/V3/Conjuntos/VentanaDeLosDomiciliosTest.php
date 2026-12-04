<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Vecino de la 502, torre 3, con un pedido: cada entrada del domiciliario cuenta un domicilio.
function conjuntoConDomiciliosALa502(): array
{
    $c = Conjunto::armar();
    $e = Pedidos::armar();
    $e->direccion = $c->direccion($e->vecino, '3', '502');
    $pedido = Flota::despachado($e);
    CarbonImmutable::setTestNow('2026-11-15 10:00:00');
    Sanctum::actingAs($c->dueno);

    $entrar = function (string $cuando) use ($c, $e, $pedido): void {
        $entrada = DB::table('complex_entries')->insertGetId([
            'complex_id' => $c->id, 'kind' => 'courier', 'method' => 'code',
            'courier_id' => Flota::domiId($e->domi), 'created_at' => $cuando, 'updated_at' => $cuando,
        ]);
        DB::table('complex_entry_sales')->insert(['complex_entry_id' => $entrada, 'sale_id' => $pedido]);
    };

    return [$c, $entrar];
}

afterEach(fn () => CarbonImmutable::setTestNow());

it('mes_pasado cuenta solo el mes anterior y dice hasta cuándo', function () {
    [, $entrar] = conjuntoConDomiciliosALa502();
    $entrar('2026-09-30 23:00:00');
    $entrar('2026-10-01 00:10:00');
    $entrar('2026-10-31 23:59:00');
    $entrar('2026-11-01 00:01:00');

    $r = $this->getJson('/v1/conjunto/residentes?ventana=mes_pasado')->assertOk();

    expect($r->json('resumen.ventana'))->toBe('mes_pasado')
        ->and($r->json('resumen.desde'))->toBe('2026-10-01')
        ->and($r->json('resumen.hasta'))->toBe('2026-10-31')
        ->and($r->json('resumen.domicilios'))->toBe(2);

    $d = $this->getJson('/v1/conjunto/residentes/detalle?ventana=mes_pasado&tower=3')->assertOk();

    expect($d->json('meta.hasta'))->toBe('2026-10-31')
        ->and(collect($d->json('data'))->firstWhere('apartment', '502')['domicilios'])->toBe(2);
});

it('las ventanas abiertas siguen sin fecha de fin', function () {
    [, $entrar] = conjuntoConDomiciliosALa502();
    $entrar('2026-11-14 09:00:00');

    $r = $this->getJson('/v1/conjunto/residentes?ventana=mes')->assertOk();

    expect($r->json('resumen.hasta'))->toBeNull()
        ->and($r->json('resumen.desde'))->toBe('2026-11-01')
        ->and($r->json('resumen.domicilios'))->toBe(1);
});

it('entre dos fechas del calendario cuenta solo ese rango, en la cifra y en la torre', function () {
    [, $entrar] = conjuntoConDomiciliosALa502();
    $entrar('2026-11-02 23:50:00');
    $entrar('2026-11-03 08:00:00');
    $entrar('2026-11-09 23:30:00');
    $entrar('2026-11-10 07:00:00');

    $r = $this->getJson('/v1/conjunto/residentes?desde=2026-11-03&hasta=2026-11-09')->assertOk();

    expect($r->json('resumen.ventana'))->toBe('rango')
        ->and($r->json('resumen.desde'))->toBe('2026-11-03')
        ->and($r->json('resumen.hasta'))->toBe('2026-11-09')
        ->and($r->json('resumen.domicilios'))->toBe(2);

    $d = $this->getJson('/v1/conjunto/residentes/detalle?desde=2026-11-03&hasta=2026-11-09&tower=3')->assertOk();

    expect($d->json('meta.desde'))->toBe('2026-11-03')
        ->and(collect($d->json('data'))->firstWhere('apartment', '502')['domicilios'])->toBe(2);
});

it('un nombre de ventana raro cae en 30 días y un rango al revés se rechaza', function () {
    conjuntoConDomiciliosALa502();

    expect($this->getJson('/v1/conjunto/residentes?ventana=cualquiera')->assertOk()->json('resumen.ventana'))->toBe('30');
    $this->getJson('/v1/conjunto/residentes?desde=2026-11-09&hasta=2026-11-03')
        ->assertStatus(422)->assertJsonValidationErrors('hasta');
});
