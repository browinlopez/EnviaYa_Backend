<?php

declare(strict_types=1);

use App\Services\DesempenoDeDomiciliarios as Desempeno;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

function dzEntregados(Pedidos $e, int $cuantos, $domi = null): array
{
    $domi ??= $e->domi;
    $ids = [];
    for ($i = 0; $i < $cuantos; $i++) {
        $id = Flota::despachado($e, $domi);
        Flota::entregar($e, $id, $domi);
        $ids[] = $id;
    }

    return $ids;
}

function dzResena(int $venta, int $domi, float $estrellas, bool $oculta = false): void
{
    DB::table('courier_reviews')->insert([
        'courier_id' => $domi, 'sale_id' => $venta, 'qualification' => $estrellas, 'status' => 1,
        'hidden_at' => $oculta ? now() : null, 'hidden_reason' => $oculta ? 'Prueba' : null, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function dzDesempeno(Pedidos $e, $test): array
{
    Flota::como($e->dueno);

    return $test->getJson('/v1/negocio/domiciliarios/desempeno')->assertOk()->json();
}

function dzFila(array $r, int $domi): array
{
    return collect($r['domiciliarios'])->firstWhere('domiciliary_id', $domi);
}

it('con diez entregas a tiempo y cinco estrellas queda en Oro, con su contexto de plata', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    $ids = dzEntregados($e, 10);
    dzResena($ids[0], $domi, 5);

    $fila = dzFila(dzDesempeno($e, $this), $domi);

    expect($fila['score'])->toEqual(100)
        ->and($fila['tier'])->toBe('oro')
        ->and($fila['provisional'])->toBeFalse()
        ->and($fila['muestra'])->toEqual(['asignaciones' => 10, 'entregados' => 10, 'resenas' => 1])
        ->and((float) $fila['contexto']['ventas'])->toEqual((float) DB::table('sales')->whereIn('id', $ids)->sum('total'))
        ->and($fila['semanas'])->toHaveCount(8)
        ->and(array_sum(array_column($fila['semanas'], 'entregas')))->toBe(10)
        ->and($fila['semanas'][7]['entregas'])->toBe(10)
        ->and($fila['semanas'][7]['desde'])->toBe(now()->subDays(6)->toDateString())
        ->and((float) $fila['contexto']['le_pagas'])->toEqual((float) DB::table('sales')->whereIn('id', $ids)->sum('courier_fee'));
});

it('con menos de diez entregas sale Provisional aunque tenga puntaje', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    dzEntregados($e, 2);

    $r = dzDesempeno($e, $this);
    expect(dzFila($r, $domi)['tier'])->toBe('provisional')
        ->and(dzFila($r, $domi)['score'])->toEqual(100)
        ->and($r['niveles']['provisional'])->toBe(1);
});

it('los pedidos de otra tienda no cuentan y un X-Negocio ajeno da 403', function () {
    $e = Pedidos::armar();
    $ajena = Pedidos::armar();
    dzEntregados($ajena, 1);

    $r = dzDesempeno($e, $this);
    expect(dzFila($r, Flota::domiId($e->domi))['muestra']['entregados'])->toBe(0)
        ->and(collect($r['domiciliarios'])->pluck('domiciliary_id'))->not->toContain(Flota::domiId($ajena->domi));

    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/negocio/domiciliarios/desempeno', ['X-Negocio' => (string) $ajena->negocio->id])->assertForbidden();
});

it('lo del comprador o la dirección no le resta; el producto dañado sí', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    dzEntregados($e, 1);

    foreach (['no_contesta', 'cliente_cancelo', 'direccion_incorrecta'] as $motivo) {
        $id = Flota::despachado($e);
        Flota::como($e->domi);
        $this->postJson("/v1/domiciliaries/orders/{$id}/novedad", ['motivo' => $motivo])->assertCreated();
    }
    expect(dzFila(dzDesempeno($e, $this), $domi)['metricas']['entrega'])->toEqual(['valor' => 1, 'base' => 1]);

    $id = Flota::despachado($e);
    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/orders/{$id}/novedad", ['motivo' => 'producto_danado'])->assertCreated();
    expect(dzFila(dzDesempeno($e, $this), $domi)['metricas']['entrega'])->toEqual(['valor' => 0.5, 'base' => 2]);
});

it('soltar un pedido baja el cumplimiento y la reasignación resta aparte', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    dzEntregados($e, 1);

    $id = Flota::despachado($e);
    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/orders/{$id}/soltar", ['motivo' => 'lejos'])->assertOk();

    $otro = Flota::otroDomi($e->negocio);
    $id2 = Flota::despachado($e);
    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/orders/{$id2}/asignar-domiciliario", ['domiciliary_id' => Flota::domiId($otro)])->assertOk();

    $m = dzFila(dzDesempeno($e, $this), $domi)['metricas'];
    expect($m['cumplimiento'])->toEqual(['valor' => 0.6667, 'base' => 3])
        ->and($m['reasignaciones'])->toEqual(['valor' => 0.3333, 'base' => 1]);
});

it('las reseñas ocultas o de otra tienda no cuentan en la calidad', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    $ids = dzEntregados($e, 2);
    dzResena($ids[0], $domi, 3);
    dzResena($ids[1], $domi, 1, oculta: true);

    $ajena = Pedidos::armar();
    DB::table('business_couriers')->insert(['business_id' => $ajena->negocio->id, 'courier_id' => $domi, 'status' => 1]);
    $deAlla = dzEntregados($ajena, 1, $e->domi);
    dzResena($deAlla[0], $domi, 1);

    expect(dzFila(dzDesempeno($e, $this), $domi)['metricas']['calidad'])->toEqual(['valor' => 0.5, 'base' => 1]);
});

it('la ruta fija no cae en la ficha del domiciliario y lo de hace más de 30 días pasa al periodo anterior', function () {
    $e = Pedidos::armar();
    dzEntregados($e, 1);

    Flota::como($e->dueno);
    $this->getJson('/v1/negocio/domiciliarios/desempeno')->assertOk()->assertJsonStructure(['periodo', 'domiciliarios', 'niveles']);

    $fila = dzFila(app(Desempeno::class)->deLaTienda($e->negocio->id, CarbonImmutable::now()->addDays(31)), Flota::domiId($e->domi));
    expect($fila['score'])->toBeNull()->and($fila['muestra']['entregados'])->toBe(0);
});

function dzM(?float $calidad, ?float $entrega, ?float $puntualidad, ?float $cumplimiento, ?float $reasignadas = 0.0): array
{
    $v = fn ($x) => ['valor' => $x, 'base' => 1];

    return ['calidad' => $v($calidad), 'entrega' => $v($entrega), 'puntualidad' => $v($puntualidad),
        'cumplimiento' => $v($cumplimiento), 'reasignaciones' => $v($reasignadas)];
}

it('la fórmula pesa 40/30/15/15, reparte lo que falta y resta las reasignaciones', function () {
    expect(Desempeno::puntaje(dzM(1, 1, 1, 1)))->toEqual(100)
        ->and(Desempeno::puntaje(dzM(0.5, 1, 1, 1)))->toEqual(80)
        ->and(Desempeno::puntaje(dzM(null, 1, 0, 1)))->toEqual(75)
        ->and(Desempeno::puntaje(dzM(1, 1, 1, 1, 1)))->toEqual(95)
        ->and(Desempeno::puntaje(dzM(1, null, 1, 1)))->toBeNull()
        ->and(Desempeno::puntaje(dzM(null, null, null, null)))->toBeNull();
});

it('en la lista, el Provisional va detrás de los que tienen nivel aunque tenga más puntos', function () {
    $e = Pedidos::armar();
    $viejo = Flota::domiId($e->domi);
    $ids = dzEntregados($e, 10);
    dzResena($ids[0], $viejo, 4);
    $nuevo = Flota::otroDomi($e->negocio);
    dzEntregados($e, 1, $nuevo);

    $orden = collect(dzDesempeno($e, $this)['domiciliarios'])->pluck('domiciliary_id')->all();
    expect(array_slice($orden, 0, 2))->toBe([$viejo, Flota::domiId($nuevo)]);
});

it('los niveles cortan en 85 y 70', function () {
    expect(Desempeno::nivel(85, false))->toBe('oro')
        ->and(Desempeno::nivel(84.9, false))->toBe('plata')
        ->and(Desempeno::nivel(70, false))->toBe('plata')
        ->and(Desempeno::nivel(69.9, false))->toBe('bronce')
        ->and(Desempeno::nivel(99, true))->toBe('provisional')
        ->and(Desempeno::nivel(null, false))->toBe('provisional');
});
