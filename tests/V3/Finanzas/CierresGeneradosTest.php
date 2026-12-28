<?php

declare(strict_types=1);

use App\Models\Business;
use App\Models\User;
use App\Services\Negocios\CierresDeLaTienda;
use App\Services\Negocios\CierresQueFaltan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// Vende por mostrador en efectivo el día y la hora dados (hora de Bogotá).
function ventaDelDia(Business $negocio, string $cuando, int $precio, int $cuantas): void
{
    Carbon::setTestNow(Carbon::parse($cuando, 'America/Bogota'));
    $producto = Surtido::oferta($negocio, $precio, 10);
    test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $producto->product_id, 'amount' => $cuantas]], 'forma_de_pago' => 'efectivo',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
}

// Búho vendió el 4 y el 5 de enero y nadie cerró; hoy es el 6 y también vendió.
/** @return array{0: User, 1: Business} */
function diasSinCerrar(): array
{
    Carbon::setTestNow(Carbon::parse('2027-01-04 09:00:00', 'America/Bogota'));
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);
    ventaDelDia($negocio, '2027-01-04 10:00:00', 2000, 1);
    ventaDelDia($negocio, '2027-01-05 23:30:00', 3500, 2);
    ventaDelDia($negocio, '2027-01-06 08:00:00', 1000, 1);

    return [$dueno, $negocio];
}

it('genera los cierres de los días pasados sin cierre, sin conteo y marcados', function () {
    [$dueno, $negocio] = diasSinCerrar();

    expect(app(CierresQueFaltan::class)->generar())->toBe(['generados' => 2, 'fallidos' => 0]);

    $filas = DB::table('cash_day_closings')->where('business_id', $negocio->id)->orderBy('day')->get();
    expect($filas->pluck('day')->map(fn ($d) => (string) $d)->all())->toBe(['2027-01-04', '2027-01-05']);
    $quinto = $filas[1];
    expect((bool) $quinto->generated)->toBeTrue()
        ->and($quinto->cash_day_count_id)->toBeNull()
        ->and($quinto->counted_amount)->toBeNull()
        ->and($quinto->difference)->toBeNull()
        ->and((float) $quinto->expected_amount)->toBe(7000.0)
        ->and($quinto->notes)->toBe(CierresDeLaTienda::NOTA_GENERADO)
        ->and((int) $quinto->closed_by)->toBe((int) $dueno->id);
});

it('la foto trae las cifras de su día, no las de otro', function () {
    [, $negocio] = diasSinCerrar();
    app(CierresQueFaltan::class)->generar();

    $foto = json_decode((string) DB::table('cash_day_closings')->where('business_id', $negocio->id)
        ->where('day', '2027-01-05')->value('snapshot'), true);
    expect($foto['fecha'])->toBe('2027-01-05')
        ->and((float) $foto['ventas'])->toBe(7000.0)
        ->and((float) $foto['mostrador']['efectivo'])->toBe(7000.0)
        ->and((float) $foto['caja']['debes_tener'])->toBe(7000.0)
        ->and($foto)->not->toHaveKey('cierre')
        ->and($foto)->not->toHaveKey('puede_cerrar');
});

it('no genera el de hoy ni duplica si se vuelve a correr', function () {
    [, $negocio] = diasSinCerrar();
    app(CierresQueFaltan::class)->generar();

    expect(app(CierresQueFaltan::class)->generar())->toBe(['generados' => 0, 'fallidos' => 0])
        ->and(DB::table('cash_day_closings')->where('business_id', $negocio->id)->count())->toBe(2)
        ->and(DB::table('cash_day_closings')->where('day', '2027-01-06')->exists())->toBeFalse();
});

it('no toca un día que ya se cerró con conteo', function () {
    [, $negocio] = diasSinCerrar();
    $conteo = DB::table('cash_day_counts')->insertGetId([
        'business_id' => $negocio->id, 'day' => '2027-01-05', 'expected_amount' => 7000, 'counted_amount' => 7000,
        'counted_by' => null, 'notes' => 'Di mal un vuelto',
    ]);
    DB::table('cash_day_closings')->insert([
        'business_id' => $negocio->id, 'day' => '2027-01-05', 'cash_day_count_id' => $conteo,
        'expected_amount' => 7000, 'counted_amount' => 7000, 'difference' => 0, 'snapshot' => '{}',
    ]);

    expect(app(CierresQueFaltan::class)->generar())->toBe(['generados' => 1, 'fallidos' => 0])
        ->and(DB::table('cash_day_closings')->where('day', '2027-01-05')->count())->toBe(1);
});

it('la base no deja un cierre generado con conteo ni uno contado sin conteo', function () {
    [, $negocio] = diasSinCerrar();

    expect(fn () => DB::transaction(fn () => DB::table('cash_day_closings')->insert([
        'business_id' => $negocio->id, 'day' => '2027-01-05', 'expected_amount' => 7000,
        'counted_amount' => 7000, 'difference' => 0, 'generated' => true, 'snapshot' => '{}',
    ])))->toThrow(Illuminate\Database\QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('cash_day_closings')->insert([
        'business_id' => $negocio->id, 'day' => '2027-01-05', 'expected_amount' => 7000, 'snapshot' => '{}',
    ])))->toThrow(Illuminate\Database\QueryException::class);
});

it('la migración de datos genera los cierres que faltan', function () {
    [, $negocio] = diasSinCerrar();

    (require database_path('migrations_v3/2027_01_10_110000_generar_los_cierres_que_faltan.php'))->up();

    expect(DB::table('cash_day_closings')->where('business_id', $negocio->id)->where('generated', true)->count())->toBe(2);
});

it('un día que falla se registra y los demás se generan', function () {
    [, $negocio] = diasSinCerrar();
    $real = app(CierresDeLaTienda::class);
    $falla = Mockery::mock(CierresDeLaTienda::class);
    $falla->shouldReceive('generarSinConteo')->andReturnUsing(function (int $n, $dia, ?int $quien) use ($real) {
        if ($dia->toDateString() === '2027-01-04') {
            throw new RuntimeException('se cayó');
        }

        return $real->generarSinConteo($n, $dia, $quien);
    });

    expect((new CierresQueFaltan($falla))->generar())->toBe(['generados' => 1, 'fallidos' => 1])
        ->and(DB::table('cash_day_closings')->where('business_id', $negocio->id)->pluck('day')->map(fn ($d) => (string) $d)->all())
        ->toBe(['2027-01-05']);
});

it('el historial, el detalle y el panel dicen «Sin contar · generado después»', function () {
    [$dueno, $negocio] = diasSinCerrar();
    app(CierresQueFaltan::class)->generar();
    $id = (int) DB::table('cash_day_closings')->where('day', '2027-01-05')->value('id');

    Sanctum::actingAs($dueno);
    $this->getJson('/v1/negocio/cierres?desde=2027-01-04&hasta=2027-01-06')->assertOk()
        ->assertJsonPath('data.0.estado', 'sin_cerrar')
        ->assertJsonPath('data.1.estado', 'sin_contar')->assertJsonPath('data.1.generado', true)
        ->assertJsonPath('data.1.rotulo', 'Sin contar · generado después')
        ->assertJsonPath('data.1.contado', null)->assertJsonPath('data.1.diferencia', null)
        ->assertJsonPath('data.1.esperado', 7000);
    $this->getJson("/v1/negocio/cierres/{$id}")->assertOk()
        ->assertJsonPath('data.cierre.estado', 'sin_contar')->assertJsonPath('data.cierre.nota', CierresDeLaTienda::NOTA_GENERADO);
    $this->get("/v1/negocio/cierres/{$id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
    $this->get('/v1/negocio/cierres/excel?desde=2027-01-04&hasta=2027-01-06')->assertOk();

    Sanctum::actingAs(Personas::con(4));
    $this->getJson("/v1/admin/tiendas/{$negocio->id}/cierres?desde=2027-01-05&hasta=2027-01-05")->assertOk()
        ->assertJsonPath('data.0.estado', 'sin_contar')->assertJsonPath('data.0.generado', true);
    $this->getJson("/v1/admin/tiendas/{$negocio->id}/cierres/{$id}")->assertOk()
        ->assertJsonPath('data.cierre.rotulo', 'Sin contar · generado después');
});

it('un cierre con conteo sigue diciendo si cuadró y no está marcado', function () {
    [, $negocio] = diasSinCerrar();
    $conteo = DB::table('cash_day_counts')->insertGetId([
        'business_id' => $negocio->id, 'day' => '2027-01-05', 'expected_amount' => 7000, 'counted_amount' => 6500,
        'counted_by' => null, 'notes' => 'Di mal un vuelto',
    ]);
    DB::table('cash_day_closings')->insert([
        'business_id' => $negocio->id, 'day' => '2027-01-05', 'cash_day_count_id' => $conteo,
        'expected_amount' => 7000, 'counted_amount' => 6500, 'difference' => -500, 'snapshot' => '{}',
    ]);

    $fila = app(CierresDeLaTienda::class)->ultimoDelDia((int) $negocio->id, Carbon::parse('2027-01-05'));
    expect($fila['estado'])->toBe('falto')->and($fila['generado'])->toBeFalse()->and($fila['rotulo'])->toBeNull()
        ->and($fila['contado'])->toBe(6500.0);
});
