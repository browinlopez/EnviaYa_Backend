<?php

declare(strict_types=1);

use App\Services\Negocios\HorarioDelNegocio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\V3\Ventas\Pedidos;

// La app manda la hora en UTC: «5 p. m.» de Bogotá llegaba como 22:00Z y se rechazaba.
beforeEach(function () {
    Queue::fake();
    // Mañana y no una fecha fija: el surtido se arma con el reloj de la base, que no se congela.
    Carbon::setTestNow(Carbon::now('America/Bogota')->addDay()->setTime(6, 0));
});

afterEach(fn () => Carbon::setTestNow());

// La hora de Bogotá de hoy (o de mañana) escrita en UTC, como la manda la app con `toISOString()`.
function enUtc(int $hora, int $minuto = 0, int $dias = 0): string
{
    return Carbon::now('America/Bogota')->addDays($dias)->setTime($hora, $minuto)->utc()->format('Y-m-d\TH:i:s.v\Z');
}

function programarPara(Pedidos $e, string $utc): TestResponse
{
    return $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['is_scheduled' => true, 'delivery_date' => $utc]);
}

it('sin horario, la mañana, la tarde y la noche de Bogotá se aceptan aunque lleguen en UTC', function (int $hora, int $minuto) {
    programarPara(Pedidos::armar(), enUtc($hora, $minuto))->assertCreated();
})->with([
    'mañana, 8 a. m.' => [8, 0],
    'tarde, 5 p. m.' => [17, 0],
    'noche, 8:30 p. m.' => [20, 30],
]);

it('sin horario, la madrugada y lo que pasa de las 9 p. m. de Bogotá se rechazan', function (int $hora, int $dias) {
    programarPara(Pedidos::armar(), enUtc($hora, 0, $dias))->assertStatus(422)
        ->assertJsonPath('message', 'Los pedidos programados solo se aceptan entre 7:00 AM y 9:00 PM');
})->with([
    '2 a. m. del día siguiente' => [2, 1],
    '9 p. m.' => [21, 0],
]);

it('con horario, manda el de la tienda: dentro se acepta y fuera dice cuándo abre', function () {
    $e = Pedidos::armar();
    app(HorarioDelNegocio::class)->guardar((int) $e->negocio->getKey(), array_fill_keys(range(1, 7), [
        ['abre' => '06:00', 'cierra' => '14:00'],
    ]));

    programarPara($e, enUtc(13))->assertCreated();

    $manana = Carbon::now('America/Bogota')->addDay()->setTime(6, 0)->toIso8601String();
    programarPara($e, enUtc(17))->assertStatus(422)
        ->assertJsonPath('reason', 'fuera_de_horario')
        ->assertJsonPath('abre_de_nuevo', $manana);
});

it('con horario de noche, las 10 p. m. de Bogotá se aceptan aunque pasen de la ventana fija', function () {
    $e = Pedidos::armar();
    app(HorarioDelNegocio::class)->guardar((int) $e->negocio->getKey(), array_fill_keys(range(1, 7), [
        ['abre' => '06:00', 'cierra' => '23:00'],
    ]));

    programarPara($e, enUtc(22))->assertCreated();
});
