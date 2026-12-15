<?php

declare(strict_types=1);

use App\Models\Business;
use App\Services\Negocios\HorarioDelNegocio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

// Miércoles 2026-12-09 a las 10:00 de Bogotá: la que abre de 7 a 9 ya cerró y abre mañana.
beforeEach(fn () => Carbon::setTestNow(Carbon::parse('2026-12-09 10:00', 'America/Bogota')));

afterEach(fn () => Carbon::setTestNow());

function cerradaPorHorario(Business $negocio): void
{
    app(HorarioDelNegocio::class)->guardar(
        (int) $negocio->getKey(),
        array_fill_keys(range(1, 6), [['abre' => '07:00', 'cierra' => '09:00']]),
    );
}

function enPausa(Business $negocio, ?Carbon $hasta = null): void
{
    DB::table('businesses')->where('id', $negocio->getKey())
        ->update(['is_accepting_orders' => false, 'accepting_until' => $hasta]);
}

/** @return Collection<int, array<string, mixed>> */
function filasDe(array $lista, Business ...$negocios): Collection
{
    $ids = array_map(fn (Business $n) => (int) $n->getKey(), $negocios);

    return collect($lista)->filter(fn ($n) => in_array((int) $n['business_id'], $ids, true))->values();
}

function horaEnBogota(?string $iso): ?string
{
    return $iso === null ? null : Carbon::parse($iso)->timezone('America/Bogota')->format('Y-m-d H:i');
}

it('la cerrada por horario sale en el inicio, con el motivo y cuándo abre', function () {
    $cerrada = Tiendas::crear();
    cerradaPorHorario($cerrada);
    Sanctum::actingAs(Personas::con(1));

    $r = $this->getJson('/v1/businesses/index?light=1&lat='.Tiendas::LAT.'&lng='.Tiendas::LNG)->assertOk();
    $fila = filasDe($r->json('businesses'), $cerrada)->first();

    expect($fila)->not->toBeNull()
        ->and($fila['accepting_orders'])->toBeFalse()
        ->and($fila['motivo_cerrado'])->toBe('horario')
        ->and(horaEnBogota($fila['abre_de_nuevo']))->toBe('2026-12-10 07:00');
});

it('la que está en pausa sale en el listado público, y la pausa con hora dice cuándo vuelve', function () {
    $sinHora = Tiendas::crear();
    $conHora = Tiendas::crear();
    enPausa($sinHora);
    enPausa($conHora, Carbon::parse('2026-12-09 16:00', 'America/Bogota'));

    $lista = $this->getJson('/v1/top-businesses-free?light=1')->assertOk()->json('businesses');
    $porId = filasDe($lista, $sinHora, $conHora)->keyBy('business_id');

    expect($porId[$sinHora->getKey()]['accepting_orders'])->toBeFalse()
        ->and($porId[$sinHora->getKey()]['motivo_cerrado'])->toBe('pausa')
        ->and($porId[$sinHora->getKey()]['abre_de_nuevo'])->toBeNull()
        ->and($porId[$conHora->getKey()]['motivo_cerrado'])->toBe('pausa')
        ->and(horaEnBogota($porId[$conHora->getKey()]['abre_de_nuevo']))->toBe('2026-12-09 16:00');
});

it('la abierta no trae motivo ni hora de apertura', function () {
    $abierta = Tiendas::crear();

    $fila = filasDe($this->getJson('/v1/top-businesses-free?light=1')->json('businesses'), $abierta)->first();

    expect($fila['accepting_orders'])->toBeTrue()
        ->and($fila['motivo_cerrado'])->toBeNull()
        ->and($fila['abre_de_nuevo'])->toBeNull();
});

it('las abiertas van primero aunque la cerrada esté más cerca o tenga mejor nota', function () {
    $cerradaCerca = Tiendas::crear();
    $cerradaCerca->forceFill(['qualification' => 5])->save();
    cerradaPorHorario($cerradaCerca);
    $abiertaLejos = Tiendas::crear(['latitude' => 4.70, 'longitude' => -74.05]);
    $abiertaLejos->forceFill(['qualification' => 3])->save();
    Sanctum::actingAs(Personas::con(1));

    $cercania = $this->getJson('/v1/businesses/index?light=1&lat='.Tiendas::LAT.'&lng='.Tiendas::LNG)
        ->assertOk()->json('businesses');
    $nota = $this->getJson('/v1/businesses/top-businesses?light=1')->assertOk()->json('businesses');

    foreach ([$cercania, $nota] as $lista) {
        expect(filasDe($lista, $cerradaCerca, $abiertaLejos)->pluck('business_id')->map(fn ($i) => (int) $i)->all())
            ->toBe([(int) $abiertaLejos->getKey(), (int) $cerradaCerca->getKey()]);
    }
});

it('en favoritos también salen las cerradas, detrás de las abiertas', function () {
    $pausada = Tiendas::crear();
    $abierta = Tiendas::crear();
    enPausa($pausada);
    Sanctum::actingAs(Personas::con(1));
    $this->postJson('/v1/favorites/toggle', ['busines_id' => $pausada->getKey()])->assertSuccessful();
    $this->postJson('/v1/favorites/toggle', ['busines_id' => $abierta->getKey()])->assertSuccessful();

    $filas = filasDe($this->postJson('/v1/favorites/index', ['light' => 1])->assertOk()->json('favorites'),
        $pausada, $abierta);

    expect($filas->pluck('business_id')->map(fn ($i) => (int) $i)->all())
        ->toBe([(int) $abierta->getKey(), (int) $pausada->getKey()])
        ->and($filas[1]['motivo_cerrado'])->toBe('pausa');
});

it('verla en la lista no deja pedirle: el pedido sigue rechazado con el motivo', function () {
    $e = Pedidos::armar();
    cerradaPorHorario($e->negocio);
    Sanctum::actingAs(Personas::con(1));

    $lista = $this->getJson('/v1/top-businesses-free?light=1')->assertOk()->json('businesses');
    expect(filasDe($lista, $e->negocio)->first()['accepting_orders'])->toBeFalse();

    $r = $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertStatus(422);

    expect($r->json('reason'))->toBe('negocio_cerrado')
        ->and(DB::table('sales')->where('business_id', $e->negocio->getKey())->count())->toBe(0);
});

it('la ficha también dice por qué está cerrada', function () {
    $negocio = Tiendas::crear();
    enPausa($negocio);
    Sanctum::actingAs(Personas::con(1));

    $this->postJson('/v1/businesses/show', ['busines_id' => $negocio->getKey()])->assertOk()
        ->assertJsonPath('accepting_orders', false)->assertJsonPath('motivo_cerrado', 'pausa');
});
