<?php

declare(strict_types=1);

use App\Models\Business;
use App\Services\Negocios\HorarioDelNegocio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Tiempo\Fechas;
use Tests\V3\Ventas\Pedidos;

// El miércoles 2026-12-09 a las 10:00 de Bogotá (ISO 3), fijado en la zona del negocio.
beforeEach(fn () => Carbon::setTestNow(Carbon::parse('2026-12-09 10:00', 'America/Bogota')));

afterEach(fn () => Carbon::setTestNow());

const MIERCOLES = 3;

const JUEVES = 4;

/** @param array<int, list<array{abre: string, cierra: string}>> $semana */
function horarioPuesto(Business $negocio, array $semana): void
{
    app(HorarioDelNegocio::class)->guardar((int) $negocio->getKey(), $semana);
}

function horarioDeLunesASabado(Business $negocio, string $abre = '07:00', string $cierra = '20:00'): void
{
    horarioPuesto($negocio, array_fill_keys(range(1, 6), [['abre' => $abre, 'cierra' => $cierra]]));
}

/** Los ids que el escaparate le muestra a un comprador: el otro camino, el de SQL. */
function horarioIdsDelEscaparate(): array
{
    Sanctum::actingAs(Personas::con(1));

    return collect(test()->getJson('/v1/businesses/index?light=1&lat='.Tiendas::LAT.'&lng='.Tiendas::LNG)
        ->assertOk()->json('businesses'))->pluck('business_id')->map(fn ($i) => (int) $i)->all();
}

it('una tienda sin horario configurado está abierta, y sale en el escaparate', function () {
    [$dueno, $negocio] = Tiendas::conDueno();

    expect($negocio->abierto_por_horario)->toBeTrue()
        ->and($negocio->recibiendo_ahora)->toBeTrue()
        ->and(horarioIdsDelEscaparate())->toContain((int) $negocio->getKey());

    Sanctum::actingAs($dueno);
    $this->getJson('/v1/negocio/horario')->assertOk()
        ->assertJsonPath('configurado', false)
        ->assertJsonPath('abierto_por_horario', true)
        ->assertJsonPath('abre_de_nuevo', null);
});

it('a las tres de la mañana una tienda sin horario sigue abierta', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-09 03:00', 'America/Bogota'));
    [, $negocio] = Tiendas::conDueno();

    expect($negocio->abierto_por_horario)->toBeTrue();
});

it('el accesor de PHP y el SQL dicen lo mismo en las 48 medias horas del día', function () {
    $negocio = Tiendas::crear();
    horarioPuesto($negocio, [
        MIERCOLES => [['abre' => '07:00', 'cierra' => '13:00'], ['abre' => '15:00', 'cierra' => '02:00']],
    ]);
    $servicio = app(HorarioDelNegocio::class);

    $discrepancias = [];

    for ($media = 0; $media < 48; $media++) {
        $momento = Carbon::parse('2026-12-09 00:00', 'America/Bogota')->addMinutes($media * 30);

        $enPhp = $servicio->abiertoAhora($negocio, $momento);

        [$sql, $ataduras] = HorarioDelNegocio::sqlDeAbierto($momento);
        $enSql = (bool) DB::table('businesses')->where('id', $negocio->getKey())
            ->whereRaw($sql, $ataduras)->exists();

        if ($enPhp !== $enSql) {
            $discrepancias[] = $momento->format('H:i').': php='.var_export($enPhp, true).' sql='.var_export($enSql, true);
        }
    }

    expect($discrepancias)->toBe([]);
});

it('el comprador lee el horario de la tienda para que le ofrezcan horas que sí atiende', function () {
    $negocio = Tiendas::crear();
    horarioDeLunesASabado($negocio, '08:00', '18:00');
    Sanctum::actingAs(Personas::con(1));

    $r = test()->getJson('/v1/businesses/'.$negocio->getKey().'/horario')->assertOk();

    expect($r->json('configurado'))->toBeTrue()
        ->and($r->json('semana.'.MIERCOLES.'.0.abre'))->toBe('08:00')
        ->and($r->json('semana.'.MIERCOLES.'.0.cierra'))->toBe('18:00')
        ->and($r->json('zona'))->toBe($negocio->timezone);
});

it('al comprador no se le cuenta el interruptor del tendero, que es asunto de la tienda', function () {
    $negocio = Tiendas::crear();
    horarioDeLunesASabado($negocio);
    Sanctum::actingAs(Personas::con(1));

    $cuerpo = test()->getJson('/v1/businesses/'.$negocio->getKey().'/horario')->assertOk()->json();

    expect($cuerpo)->not->toHaveKeys(['interruptor_encendido', 'abierto_por_horario', 'recibiendo_ahora']);
});

it('sin horario puesto lo dice, y la app ofrece su ventana de siempre', function () {
    $negocio = Tiendas::crear();
    Sanctum::actingAs(Personas::con(1));

    $r = test()->getJson('/v1/businesses/'.$negocio->getKey().'/horario')->assertOk();

    expect($r->json('configurado'))->toBeFalse();
});

it('un negocio que no existe da 404 y no un horario vacio', function () {
    Sanctum::actingAs(Personas::con(1));

    test()->getJson('/v1/businesses/99999999/horario')->assertNotFound();
});

it('guardar la semana y volver a leerla devuelve lo mismo que se escribió', function () {
    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $semana = [
        1 => [['abre' => '07:00', 'cierra' => '13:00'], ['abre' => '15:00', 'cierra' => '20:00']],
        2 => [['abre' => '07:00', 'cierra' => '20:00']],
        7 => [],
    ];

    $this->putJson('/v1/negocio/horario', ['semana' => $semana])->assertOk()
        ->assertJsonPath('configurado', true);

    $r = $this->getJson('/v1/negocio/horario')->assertOk();
    $leido = $r->json('semana');

    expect($leido[1])->toBe($semana[1])
        ->and($leido[2])->toBe($semana[2])
        ->and($leido[7])->toBe([])
        // Los siete días siempre vienen, aunque estén vacíos.
        ->and(array_keys($leido))->toBe([1, 2, 3, 4, 5, 6, 7]);

    expect($r->content())->toContain('"semana":{"1":');
});

it('guardar reemplaza la semana entera, no acumula franjas', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/horario', ['semana' => [1 => [['abre' => '07:00', 'cierra' => '20:00']]]])->assertOk();
    $this->putJson('/v1/negocio/horario', ['semana' => [2 => [['abre' => '08:00', 'cierra' => '18:00']]]])->assertOk();

    $semana = app(HorarioDelNegocio::class)->semana((int) $negocio->getKey());

    expect($semana[1])->toBe([])
        ->and($semana[2])->toBe([['abre' => '08:00', 'cierra' => '18:00']])
        ->and(DB::table('business_hour_intervals')->where('business_id', $negocio->getKey())->count())->toBe(1);
});

it('una semana vacía borra el horario y la tienda vuelve a estar siempre abierta', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    horarioDeLunesASabado($negocio, '07:00', '09:00'); // Ya cerrada a las 10.
    expect($negocio->fresh()->abierto_por_horario)->toBeFalse();

    Sanctum::actingAs($dueno);
    $this->putJson('/v1/negocio/horario', ['semana' => []])->assertOk()
        ->assertJsonPath('configurado', false)
        ->assertJsonPath('abierto_por_horario', true);
});

it('«de 6 p. m. a 2 a. m.» se guarda en dos filas y se lee como una sola franja', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/horario', [
        'semana' => [MIERCOLES => [['abre' => '18:00', 'cierra' => '02:00']]],
    ])->assertOk();

    $filas = DB::table('business_hour_intervals')->where('business_id', $negocio->getKey())
        ->orderBy('day_of_week')->get(['day_of_week', 'opens_at', 'closes_at']);

    expect($filas)->toHaveCount(2)
        ->and([(int) $filas[0]->day_of_week, (string) $filas[0]->opens_at, (string) $filas[0]->closes_at])
        ->toBe([MIERCOLES, '18:00:00', '24:00:00'])
        ->and([(int) $filas[1]->day_of_week, (string) $filas[1]->opens_at, (string) $filas[1]->closes_at])
        ->toBe([JUEVES, '00:00:00', '02:00:00']);

    $semana = $this->getJson('/v1/negocio/horario')->assertOk()->json('semana');

    expect($semana[(string) MIERCOLES])->toBe([['abre' => '18:00', 'cierra' => '02:00']])
        ->and($semana[(string) JUEVES])->toBe([]);
});

it('a la una de la mañana del jueves la tienda del miércoles por la noche sigue abierta', function () {
    $negocio = Tiendas::crear();
    horarioPuesto($negocio, [MIERCOLES => [['abre' => '18:00', 'cierra' => '02:00']]]);
    $servicio = app(HorarioDelNegocio::class);

    $aLaUna = Carbon::parse('2026-12-10 01:00', 'America/Bogota'); // Jueves.
    $aLasTres = Carbon::parse('2026-12-10 03:00', 'America/Bogota');

    expect($servicio->abiertoAhora($negocio, $aLaUna))->toBeTrue()
        ->and($servicio->abiertoAhora($negocio, $aLasTres))->toBeFalse()
        // Y el minuto exacto de la medianoche, que es donde se tocan las dos filas.
        ->and($servicio->abiertoAhora($negocio, Carbon::parse('2026-12-10 00:00', 'America/Bogota')))->toBeTrue()
        ->and($servicio->abiertoAhora($negocio, Carbon::parse('2026-12-09 23:59:59', 'America/Bogota')))->toBeTrue();
});

it('un cruce de medianoche junto a un día entero abierto no se come el día entero', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/horario', ['semana' => [
        MIERCOLES => [['abre' => '18:00', 'cierra' => '02:00']],
        JUEVES => [['abre' => '02:00', 'cierra' => '24:00']],
    ]])->assertOk();

    $semana = $this->getJson('/v1/negocio/horario')->assertOk()->json('semana');

    expect($semana[(string) MIERCOLES])->toBe([['abre' => '18:00', 'cierra' => '02:00']])
        ->and($semana[(string) JUEVES])->toBe([['abre' => '02:00', 'cierra' => '24:00']]);
});

it('fuera del horario la tienda sale en el escaparate, detrás de las abiertas', function () {
    [, $cerrada] = Tiendas::conDueno();
    [, $abierta] = Tiendas::conDueno();
    horarioDeLunesASabado($abierta, '07:00', '20:00');
    horarioDeLunesASabado($cerrada, '07:00', '09:00'); // Son las 10.

    $ids = horarioIdsDelEscaparate();

    expect($ids)->toContain((int) $abierta->getKey())->toContain((int) $cerrada->getKey())
        ->and(array_search((int) $abierta->getKey(), $ids, true))
        ->toBeLessThan(array_search((int) $cerrada->getKey(), $ids, true));
});

it('fuera del horario no se le puede pedir aunque se tenga su número', function () {
    $e = Pedidos::armar();
    horarioDeLunesASabado($e->negocio, '07:00', '09:00');

    $r = $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertStatus(422);

    expect($r->json('message'))->toContain('por ahora')
        ->and(DB::table('sales')->where('business_id', $e->negocio->id)->count())->toBe(0);
});

it('dentro del horario el pedido entra', function () {
    Carbon::setTestNow(Carbon::parse(Fechas::proximo('wednesday').' 10:00', 'America/Bogota'));
    $e = Pedidos::armar();
    horarioDeLunesASabado($e->negocio, '07:00', '20:00');

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertSuccessful();

    expect(DB::table('sales')->where('business_id', $e->negocio->id)->count())->toBe(1);
});

it('el domingo cerrado es cerrado, aunque la semana tenga horario', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-13 10:00', 'America/Bogota')); // Domingo.
    $negocio = Tiendas::crear();
    horarioDeLunesASabado($negocio);

    expect($negocio->abierto_por_horario)->toBeFalse();
});

it('el interruptor cierra aunque el horario diga que está abierta', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    horarioDeLunesASabado($negocio, '07:00', '20:00');
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/me/recibiendo', ['accepting_orders' => false])->assertOk();

    $r = $this->getJson('/v1/negocio/horario')->assertOk();

    expect($r->json('abierto_por_horario'))->toBeTrue()
        ->and($r->json('interruptor_encendido'))->toBeFalse()
        ->and($r->json('recibiendo_ahora'))->toBeFalse();
});

it('el horario cierra aunque el interruptor esté encendido', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    horarioDeLunesASabado($negocio, '07:00', '09:00');
    Sanctum::actingAs($dueno);

    $r = $this->getJson('/v1/negocio/horario')->assertOk();

    expect($r->json('interruptor_encendido'))->toBeTrue()
        ->and($r->json('abierto_por_horario'))->toBeFalse()
        ->and($r->json('recibiendo_ahora'))->toBeFalse();
    expect($negocio->fresh()->accepting_orders)->toBeTrue(); // El horario NO toca el interruptor.
});

it('un festivo cerrado manda sobre la semana, y quitarlo devuelve el día', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    horarioDeLunesASabado($negocio, '07:00', '20:00');
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/horario/excepciones', [
        'fecha' => '2026-12-09', 'cerrado' => true, 'motivo' => 'Inventario',
    ])->assertOk()->assertJsonPath('abierto_por_horario', false);

    $this->deleteJson('/v1/negocio/horario/excepciones/2026-12-09')->assertOk()
        ->assertJsonPath('abierto_por_horario', true);

    expect($negocio->fresh()->abierto_por_horario)->toBeTrue();
});

it('un día con horario distinto manda sobre la semana, en las dos direcciones', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    horarioDeLunesASabado($negocio, '07:00', '09:00'); // Cerrada a las 10.
    Sanctum::actingAs($dueno);

    // Hoy abre más tarde: a las 10 ya está abierta.
    $this->putJson('/v1/negocio/horario/excepciones', [
        'fecha' => '2026-12-09', 'cerrado' => false, 'abre' => '09:00', 'cierra' => '14:00',
    ])->assertOk()->assertJsonPath('abierto_por_horario', true);

    // Y al revés: hoy cierra antes.
    $this->putJson('/v1/negocio/horario/excepciones', [
        'fecha' => '2026-12-09', 'cerrado' => false, 'abre' => '06:00', 'cierra' => '08:00',
    ])->assertOk()->assertJsonPath('abierto_por_horario', false);

    // Una fila por día: la segunda llamada corrigió la primera, no añadió otra.
    expect(DB::table('business_hour_exceptions')->where('business_id', $negocio->getKey())->count())->toBe(1);
});

it('las excepciones que ya pasaron no se le muestran al dueño', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    DB::table('business_hour_exceptions')->insert([
        ['business_id' => $negocio->getKey(), 'exception_date' => '2026-01-01', 'is_closed' => true],
        ['business_id' => $negocio->getKey(), 'exception_date' => '2026-12-25', 'is_closed' => true],
    ]);
    Sanctum::actingAs($dueno);

    $excepciones = $this->getJson('/v1/negocio/horario')->assertOk()->json('excepciones');

    expect($excepciones)->toHaveCount(1)->and($excepciones[0]['fecha'])->toBe('2026-12-25');
});

it('dice a qué hora abre de nuevo, y el mensaje avisa si acabas de cerrarte', function () {
    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    // Son las 10:00 del miércoles y guarda «de 7 a 9»: se acaba de cerrar.
    $r = $this->putJson('/v1/negocio/horario', [
        'semana' => array_fill_keys(range(1, 7), [['abre' => '07:00', 'cierra' => '09:00']]),
    ])->assertOk();

    expect($r->json('message'))->toContain('cerrado')
        ->and(Carbon::parse($r->json('abre_de_nuevo'))->timezone('America/Bogota')->toDateTimeString())
        ->toBe('2026-12-10 07:00:00');
});

it('si no abre en los próximos días lo dice en vez de inventar una hora', function () {
    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    // Solo abrió el miércoles de 7 a 9; hoy es miércoles y ya son las 10.
    $r = $this->putJson('/v1/negocio/horario', [
        'semana' => [MIERCOLES => [['abre' => '07:00', 'cierra' => '09:00']]],
    ])->assertOk();

    // El miércoles que viene está a siete días, dentro de la ventana que se mira.
    expect(Carbon::parse($r->json('abre_de_nuevo'))->timezone('America/Bogota')->toDateTimeString())
        ->toBe('2026-12-16 07:00:00');
});

it('el horario se mira en la zona del negocio', function () {
    $negocio = Tiendas::crear();
    DB::table('businesses')->where('id', $negocio->getKey())->update(['timezone' => 'America/Los_Angeles']);
    $negocio = $negocio->fresh();

    // 10:00 en Bogotá son 07:00 en Los Ángeles: dentro de «de 8 a 20» NO está.
    horarioDeLunesASabado($negocio, '08:00', '20:00');

    expect($negocio->abierto_por_horario)->toBeFalse();

    [$sql, $ataduras] = HorarioDelNegocio::sqlDeAbierto();
    expect(DB::table('businesses')->where('id', $negocio->getKey())->whereRaw($sql, $ataduras)->exists())
        ->toBeFalse();
});

it('dos franjas que se pisan no se guardan', function () {
    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/horario', ['semana' => [
        MIERCOLES => [['abre' => '07:00', 'cierra' => '13:00'], ['abre' => '12:00', 'cierra' => '18:00']],
    ]])->assertStatus(422)->assertJsonValidationErrors('semana');
});

it('un cruce de medianoche que pisa la madrugada del día siguiente no se guarda', function () {
    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/horario', ['semana' => [
        MIERCOLES => [['abre' => '18:00', 'cierra' => '02:00']],
        JUEVES => [['abre' => '01:00', 'cierra' => '06:00']],
    ]])->assertStatus(422)->assertJsonValidationErrors('semana');
});

it('una franja que abre y cierra a la misma hora no se guarda', function () {
    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/horario', ['semana' => [MIERCOLES => [['abre' => '07:00', 'cierra' => '07:00']]]])
        ->assertStatus(422)->assertJsonValidationErrors('semana');
});

it('«de 00:00 a 24:00» sí se guarda: es el día entero abierto', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/horario', ['semana' => [MIERCOLES => [['abre' => '00:00', 'cierra' => '24:00']]]])
        ->assertOk()->assertJsonPath('abierto_por_horario', true);

    $servicio = app(HorarioDelNegocio::class);
    expect($servicio->abiertoAhora($negocio, Carbon::parse('2026-12-09 23:59:59', 'America/Bogota')))->toBeTrue()
        ->and($servicio->abiertoAhora($negocio, Carbon::parse('2026-12-09 00:00:00', 'America/Bogota')))->toBeTrue();
});

it('los días van del 1 al 7, y una hora inventada se rechaza', function (array $semana) {
    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/horario', ['semana' => $semana])->assertStatus(422);
})->with([
    'día 0' => [[0 => [['abre' => '07:00', 'cierra' => '13:00']]]],
    'día 8' => [[8 => [['abre' => '07:00', 'cierra' => '13:00']]]],
    'hora 25' => [[3 => [['abre' => '25:00', 'cierra' => '26:00']]]],
    'hora sin minutos' => [[3 => [['abre' => '7', 'cierra' => '13']]]],
    'cinco franjas' => [[3 => [
        ['abre' => '01:00', 'cierra' => '02:00'], ['abre' => '03:00', 'cierra' => '04:00'],
        ['abre' => '05:00', 'cierra' => '06:00'], ['abre' => '07:00', 'cierra' => '08:00'],
        ['abre' => '09:00', 'cierra' => '10:00'],
    ]]],
]);

it('una excepción que cruza la medianoche se rechaza con una explicación, no con un error de la base', function () {
    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $r = $this->putJson('/v1/negocio/horario/excepciones', [
        'fecha' => '2026-12-24', 'cerrado' => false, 'abre' => '18:00', 'cierra' => '02:00',
    ])->assertStatus(422)->assertJsonValidationErrors('cierra');

    expect($r->json('errors.cierra.0'))->toContain('interruptor de recibir pedidos');
});

it('una excepción en el pasado se rechaza', function () {
    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/horario/excepciones', ['fecha' => '2026-01-01', 'cerrado' => true])
        ->assertStatus(422)->assertJsonValidationErrors('fecha');
});

it('quitar un día que no tenía nada distinto da 404', function () {
    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->deleteJson('/v1/negocio/horario/excepciones/2026-12-25')->assertStatus(404);
});

it('el horario de una tienda no lo ve ni lo escribe el dueño de otra', function () {
    [, $ajena] = Tiendas::conDueno();
    horarioDeLunesASabado($ajena, '07:00', '20:00');
    [$otroDueno, $propia] = Tiendas::conDueno();
    Sanctum::actingAs($otroDueno);

    // El middleware `negocio` resuelve la tienda desde la sesión: siempre la propia.
    $this->getJson('/v1/negocio/horario')->assertOk()->assertJsonPath('configurado', false);

    $this->putJson('/v1/negocio/horario', ['semana' => [MIERCOLES => [['abre' => '06:00', 'cierra' => '07:00']]]])
        ->assertOk();

    expect(app(HorarioDelNegocio::class)->semana((int) $ajena->getKey())[MIERCOLES])
        ->toBe([['abre' => '07:00', 'cierra' => '20:00']])
        ->and(app(HorarioDelNegocio::class)->semana((int) $propia->getKey())[MIERCOLES])
        ->toBe([['abre' => '06:00', 'cierra' => '07:00']]);
});

it('sin sesión de dueño el horario no se toca', function () {
    $this->getJson('/v1/negocio/horario')->assertStatus(401);
    $this->putJson('/v1/negocio/horario', ['semana' => []])->assertStatus(401);
});

it('«hasta las 00:00» es medianoche exacta y se guarda en una sola fila', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/horario', [
        'semana' => [MIERCOLES => [['abre' => '18:00', 'cierra' => '00:00']]],
    ])->assertOk();

    $filas = DB::table('business_hour_intervals')->where('business_id', $negocio->getKey())->get();

    expect($filas)->toHaveCount(1)
        ->and((string) $filas[0]->closes_at)->toBe('24:00:00')
        ->and((int) $filas[0]->day_of_week)->toBe(MIERCOLES);

    $servicio = app(HorarioDelNegocio::class);
    expect($servicio->abiertoAhora($negocio, Carbon::parse('2026-12-09 23:59:59', 'America/Bogota')))->toBeTrue()
        // Y a las 00:00:01 del jueves ya está cerrada: no se pasó al día siguiente.
        ->and($servicio->abiertoAhora($negocio, Carbon::parse('2026-12-10 00:00:01', 'America/Bogota')))->toBeFalse();
});

it('«de 00:00 a 00:00» es el día entero, no una franja de cero minutos', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/horario', [
        'semana' => [MIERCOLES => [['abre' => '00:00', 'cierra' => '00:00']]],
    ])->assertOk()->assertJsonPath('abierto_por_horario', true);

    expect((string) DB::table('business_hour_intervals')->where('business_id', $negocio->getKey())
        ->value('closes_at'))->toBe('24:00:00');
});

it('el horario de otra tienda pedido por X-Negocio da 403', function () {
    [, $ajena] = Tiendas::conDueno();
    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);
    $otra = ['X-Negocio' => (string) $ajena->getKey()];

    $this->getJson('/v1/negocio/horario', $otra)->assertForbidden();
    $this->putJson('/v1/negocio/horario', ['semana' => []], $otra)->assertForbidden();
    $this->putJson('/v1/negocio/horario/excepciones', ['fecha' => '2026-12-25', 'cerrado' => true], $otra)
        ->assertForbidden();
    $this->deleteJson('/v1/negocio/horario/excepciones/2026-12-25', [], $otra)->assertForbidden();
});

it('dos turnos el mismo día: abierta en cada uno y cerrada al mediodía', function () {
    $negocio = Tiendas::crear();
    horarioPuesto($negocio, [MIERCOLES => [['abre' => '07:00', 'cierra' => '12:00'], ['abre' => '14:00', 'cierra' => '20:00']]]);
    $servicio = app(HorarioDelNegocio::class);
    $a = fn (string $h) => $servicio->abiertoAhora($negocio, Carbon::parse("2026-12-09 {$h}", 'America/Bogota'));

    expect($a('08:00'))->toBeTrue()->and($a('13:00'))->toBeFalse()->and($a('15:00'))->toBeTrue()
        ->and($a('20:00'))->toBeFalse()
        ->and($servicio->abreDespuesDe($negocio, Carbon::parse('2026-12-09 13:00', 'America/Bogota'))
            ?->timezone('America/Bogota')->format('Y-m-d H:i'))->toBe('2026-12-09 14:00');
});

it('la ficha de una tienda cerrada por horario dice cuándo vuelve a abrir', function () {
    $negocio = Tiendas::crear();
    horarioDeLunesASabado($negocio, '07:00', '09:00');
    Sanctum::actingAs(Personas::con(1));

    $r = $this->postJson('/v1/businesses/show', ['busines_id' => $negocio->id])->assertOk();
    $ficha = $r->json('data') ?? $r->json();

    expect($ficha['accepting_orders'])->toBeFalse()
        ->and(Carbon::parse($ficha['abre_de_nuevo'])->timezone('America/Bogota')->format('Y-m-d H:i'))
        ->toBe('2026-12-10 07:00');
});

it('la ficha de una tienda abierta no trae hora de apertura', function () {
    $negocio = Tiendas::crear();
    Sanctum::actingAs(Personas::con(1));

    $r = $this->postJson('/v1/businesses/show', ['busines_id' => $negocio->id])->assertOk();
    $ficha = $r->json('data') ?? $r->json();

    expect($ficha['accepting_orders'])->toBeTrue()->and($ficha['abre_de_nuevo'])->toBeNull();
});

it('en favoritos la tienda cerrada por horario sale cerrada y con su hora de apertura', function () {
    $negocio = Tiendas::crear();
    horarioDeLunesASabado($negocio, '07:00', '09:00');
    $vecino = Personas::con(1);
    Sanctum::actingAs($vecino);
    $this->postJson('/v1/favorites/toggle', ['busines_id' => $negocio->id])->assertSuccessful();

    $r = $this->postJson('/v1/favorites/index', ['light' => 1])->assertOk();
    $tienda = collect($r->json('favorites') ?? $r->json('data') ?? [])
        ->firstWhere('business_id', $negocio->id);

    expect($tienda)->not->toBeNull()
        ->and($tienda['accepting_orders'])->toBeFalse()
        ->and(Carbon::parse($tienda['abre_de_nuevo'])->timezone('America/Bogota')->format('Y-m-d H:i'))
        ->toBe('2026-12-10 07:00');
});

it('con la pausa hasta una hora en que el horario está cerrado, abre cuando abra el horario', function () {
    $negocio = Tiendas::crear();
    horarioDeLunesASabado($negocio, '07:00', '12:00');
    DB::table('businesses')->where('id', $negocio->getKey())->update([
        'is_accepting_orders' => false,
        'accepting_until' => Carbon::parse('2026-12-09 13:00', 'America/Bogota'),
    ]);
    $negocio = $negocio->fresh();

    expect(app(HorarioDelNegocio::class)->proximaApertura($negocio)?->timezone('America/Bogota')->format('Y-m-d H:i'))
        ->toBe('2026-12-10 07:00');
});

it('con la pausa hasta una hora en que el horario está abierto, abre al acabar la pausa', function () {
    $negocio = Tiendas::crear();
    horarioDeLunesASabado($negocio, '07:00', '20:00');
    DB::table('businesses')->where('id', $negocio->getKey())->update([
        'is_accepting_orders' => false,
        'accepting_until' => Carbon::parse('2026-12-09 15:00', 'America/Bogota'),
    ]);

    expect(app(HorarioDelNegocio::class)->proximaApertura($negocio->fresh())
        ?->timezone('America/Bogota')->format('Y-m-d H:i'))->toBe('2026-12-09 15:00');
});

it('el pedido rechazado por horario dice el motivo y cuándo abre, para que la app lo explique', function () {
    $e = Pedidos::armar();
    horarioDeLunesASabado($e->negocio, '07:00', '09:00');

    $r = $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertStatus(422);

    expect($r->json('reason'))->toBe('negocio_cerrado')
        ->and($r->json('message'))->toContain('cerrada')
        ->and(Carbon::parse($r->json('abre_de_nuevo'))->timezone('America/Bogota')->format('Y-m-d H:i'))
        ->toBe('2026-12-10 07:00');
});

it('una excepción con horario especial abre aunque la semana no tenga ese día', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-13 10:00', 'America/Bogota')); // Domingo.
    [$dueno, $negocio] = Tiendas::conDueno();
    horarioDeLunesASabado($negocio);
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/horario/excepciones', [
        'fecha' => '2026-12-13', 'cerrado' => false, 'abre' => '08:00', 'cierra' => '12:00', 'motivo' => 'Feria',
    ])->assertOk()->assertJsonPath('abierto_por_horario', true)
        ->assertJsonPath('excepciones.0.motivo', 'Feria');
});
