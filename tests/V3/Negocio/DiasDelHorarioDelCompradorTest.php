<?php

declare(strict_types=1);

use App\Models\Business;
use App\Services\Negocios\HorarioDelNegocio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// Miércoles 2026-12-09 a las 10:00 de Bogotá: los ocho días van del 09 al 16.
beforeEach(fn () => Carbon::setTestNow(Carbon::parse('2026-12-09 10:00', 'America/Bogota')));

afterEach(fn () => Carbon::setTestNow());

/** @return list<array{fecha: string, franjas: ?list<array{abre: string, cierra: string}>, motivo: ?string}> */
function diasQueVeElComprador(Business $negocio): array
{
    Sanctum::actingAs(Personas::con(1));

    return test()->getJson('/v1/businesses/'.$negocio->getKey().'/horario')->assertOk()->json('dias');
}

/** @param list<array{abre: string, cierra: string}> $franjas */
function todaLaSemanaCon(Business $negocio, array $franjas): void
{
    app(HorarioDelNegocio::class)->guardar((int) $negocio->getKey(), array_fill_keys(range(1, 7), $franjas));
}

it('una tienda de 6:00 a 21:00 manda ocho días seguidos con esa franja, desde hoy', function () {
    $negocio = Tiendas::crear();
    todaLaSemanaCon($negocio, [['abre' => '06:00', 'cierra' => '21:00']]);

    $dias = diasQueVeElComprador($negocio);

    expect($dias)->toHaveCount(8)
        ->and(array_column($dias, 'fecha'))->toBe([
            '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12',
            '2026-12-13', '2026-12-14', '2026-12-15', '2026-12-16',
        ]);

    foreach ($dias as $dia) {
        expect($dia['franjas'])->toBe([['abre' => '06:00', 'cierra' => '21:00']])
            ->and($dia['motivo'])->toBeNull();
    }
});

it('la panadería de mañana y tarde manda sus dos franjas y no el hueco del mediodía', function () {
    $negocio = Tiendas::crear();
    todaLaSemanaCon($negocio, [
        ['abre' => '05:30', 'cierra' => '10:00'],
        ['abre' => '16:00', 'cierra' => '20:00'],
    ]);

    expect(diasQueVeElComprador($negocio)[0]['franjas'])->toBe([
        ['abre' => '05:30', 'cierra' => '10:00'],
        ['abre' => '16:00', 'cierra' => '20:00'],
    ]);
});

it('un festivo cerrado sale sin franjas y con su motivo, y los demás días siguen igual', function () {
    $negocio = Tiendas::crear();
    todaLaSemanaCon($negocio, [['abre' => '06:00', 'cierra' => '21:00']]);
    app(HorarioDelNegocio::class)->ponerExcepcion((int) $negocio->getKey(), '2026-12-11', true, motivo: 'Inventario');

    $dias = collect(diasQueVeElComprador($negocio))->keyBy('fecha');

    expect($dias['2026-12-11']['franjas'])->toBe([])
        ->and($dias['2026-12-11']['motivo'])->toBe('Inventario')
        ->and($dias['2026-12-12']['franjas'])->toBe([['abre' => '06:00', 'cierra' => '21:00']]);
});

it('un día con horario distinto manda sobre la semana, también en un día que no abría', function () {
    $negocio = Tiendas::crear();
    app(HorarioDelNegocio::class)->guardar((int) $negocio->getKey(), [
        1 => [['abre' => '08:00', 'cierra' => '18:00']],
    ]);
    // El domingo 13 no abre por semana; ese día abre de 9 a 13 por la novena.
    app(HorarioDelNegocio::class)->ponerExcepcion((int) $negocio->getKey(), '2026-12-13', false, '09:00', '13:00', 'Novena');

    $dias = collect(diasQueVeElComprador($negocio))->keyBy('fecha');

    expect($dias['2026-12-13']['franjas'])->toBe([['abre' => '09:00', 'cierra' => '13:00']])
        ->and($dias['2026-12-13']['motivo'])->toBe('Novena')
        ->and($dias['2026-12-12']['franjas'])->toBe([])
        ->and($dias['2026-12-14']['franjas'])->toBe([['abre' => '08:00', 'cierra' => '18:00']]);
});

it('hasta medianoche sale como 24:00, que la app lee como fin del día', function () {
    $negocio = Tiendas::crear();
    todaLaSemanaCon($negocio, [['abre' => '18:00', 'cierra' => '00:00']]);

    expect(diasQueVeElComprador($negocio)[0]['franjas'])->toBe([['abre' => '18:00', 'cierra' => '24:00']]);
});

it('sin horario puesto cada día es «abierta siempre», no cerrada', function () {
    $negocio = Tiendas::crear();

    $dias = diasQueVeElComprador($negocio);

    expect($dias)->toHaveCount(8)
        ->and(array_unique(array_map(fn ($d) => var_export($d['franjas'], true), $dias)))->toBe(['NULL']);
});

it('los días se cuentan en la zona de la tienda y no en la del servidor', function () {
    // Las 22:00 del miércoles en Bogotá ya son el jueves al mediodía en Tokio.
    Carbon::setTestNow(Carbon::parse('2026-12-09 22:00', 'America/Bogota'));
    $negocio = Tiendas::crear();
    DB::table('businesses')->where('id', $negocio->getKey())->update(['timezone' => 'Asia/Tokyo']);
    todaLaSemanaCon($negocio, [['abre' => '06:00', 'cierra' => '21:00']]);
    app(HorarioDelNegocio::class)->ponerExcepcion((int) $negocio->getKey(), '2026-12-10', true, motivo: 'Mudanza');

    $dias = diasQueVeElComprador($negocio->fresh());

    expect($dias[0]['fecha'])->toBe('2026-12-10')
        ->and($dias[0]['franjas'])->toBe([])
        ->and($dias[0]['motivo'])->toBe('Mudanza')
        ->and($dias[7]['fecha'])->toBe('2026-12-17');
});

it('los campos de antes siguen ahí: la app vieja no se rompe', function () {
    $negocio = Tiendas::crear();
    todaLaSemanaCon($negocio, [['abre' => '06:00', 'cierra' => '21:00']]);
    Sanctum::actingAs(Personas::con(1));

    $cuerpo = test()->getJson('/v1/businesses/'.$negocio->getKey().'/horario')->assertOk()->json();

    expect($cuerpo)->toHaveKeys(['configurado', 'zona', 'semana', 'excepciones', 'abre_de_nuevo', 'dias']);
});
