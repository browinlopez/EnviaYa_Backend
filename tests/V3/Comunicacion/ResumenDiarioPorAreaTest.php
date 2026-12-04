<?php

declare(strict_types=1);

use App\Mail\ResumenDiario;
use App\Models\Area;
use App\Services\ResumenDeArea;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\V3\Identidad\Personas;

// Un domiciliario activo sin acuerdo firmado: el pendiente urgente de SST.
function domiciliarioSinAcuerdoFirmado(): int
{
    $domi = Personas::con(3);

    return (int) DB::table('couriers')->where('user_id', $domi->getKey())->value('id');
}

/** @return list<array<string, mixed>> */
function asuntosDelArea(string $codigo): array
{
    return app(ResumenDeArea::class)->asuntosDe(Area::where('code', $codigo)->firstOrFail());
}

function documentoDelDomiciliario(int $courierId, string $tipo, string $vence): void
{
    DB::table('courier_documents')->insert([
        'courier_id' => $courierId, 'type' => $tipo, 'expiration_date' => $vence, 'status' => 1,
    ]);
}

beforeEach(fn () => Carbon::setTestNow('2026-11-15 10:00:00'));
afterEach(fn () => Carbon::setTestNow());

it('sin pendientes no se escribe a nadie', function () {
    Mail::fake();
    Personas::con(4, ['area' => 'sst']);

    $this->artisan('resumen:diario')->expectsOutputToContain('No hay nada pendiente')->assertExitCode(0);

    Mail::assertNothingSent();
});

it('el asunto le toca a su área responsable', function () {
    domiciliarioSinAcuerdoFirmado();

    $asunto = collect(asuntosDelArea('sst'))->firstWhere('clave', 'sin_acuerdo');

    expect($asunto)->not->toBeNull()
        ->and($asunto['ajeno'])->toBeFalse()
        ->and($asunto['urgente'])->toBeTrue();
});

it('no le toca a las áreas que solo pueden verlo', function () {
    domiciliarioSinAcuerdoFirmado();

    // Si le llega a todos, nadie lo siente suyo y nadie lo atiende.
    expect(collect(asuntosDelArea('calidad'))->pluck('clave'))->not->toContain('sin_acuerdo');
});

it('a quien supervisa le llega lo urgente de las demás, marcado como ajeno y con su dueño', function () {
    domiciliarioSinAcuerdoFirmado();

    $asunto = collect(asuntosDelArea('gerencia'))->firstWhere('clave', 'sin_acuerdo');

    expect($asunto)->not->toBeNull()
        ->and($asunto['ajeno'])->toBeTrue()
        ->and($asunto['de'])->toBe(Area::where('code', 'sst')->value('name'));
});

it('lo no urgente de otra área no se reenvía a quien supervisa', function () {
    $courier = domiciliarioSinAcuerdoFirmado();
    DB::table('couriers')->where('id', $courier)->update(['contract_signed_at' => now()]);
    documentoDelDomiciliario($courier, 'soat', '2026-11-25');

    expect(collect(asuntosDelArea('sst'))->pluck('clave'))->toContain('documentos_por_vencer')
        ->and(collect(asuntosDelArea('gerencia'))->pluck('clave'))->not->toContain('documentos_por_vencer');
});

it('el orden pone lo urgente primero', function () {
    $courier = domiciliarioSinAcuerdoFirmado();
    documentoDelDomiciliario($courier, 'soat', '2026-11-14');
    documentoDelDomiciliario($courier, 'arl', '2026-11-25');
    documentoDelDomiciliario($courier, 'eps', '2026-11-26');

    $urgentes = array_column(asuntosDelArea('sst'), 'urgente');
    $primerNoUrgente = array_search(false, $urgentes, true);

    expect($urgentes[0])->toBeTrue()
        ->and($primerNoUrgente)->not->toBeFalse()
        ->and(array_slice($urgentes, $primerNoUrgente))->each->toBeFalse();
});

it('el correo del día le llega al área responsable', function () {
    Mail::fake();
    Personas::con(4, ['area' => 'sst']);
    domiciliarioSinAcuerdoFirmado();

    $this->artisan('resumen:diario')->assertExitCode(0);

    Mail::assertSent(ResumenDiario::class, fn ($c) => $c->area->code === 'sst'
        && collect($c->asuntos)->contains(fn ($a) => $a['clave'] === 'sin_acuerdo'));
    Mail::assertNotSent(ResumenDiario::class, fn ($c) => $c->area->code === 'calidad');
});

it('un área con pendientes y sin nadie asignado se avisa', function () {
    Mail::fake();
    domiciliarioSinAcuerdoFirmado();

    $this->artisan('resumen:diario')->expectsOutputToContain('sin nadie asignado')->assertExitCode(0);

    Mail::assertNothingSent();
});

it('la prueba en seco no envía nada', function () {
    Mail::fake();
    Personas::con(4, ['area' => 'sst']);
    domiciliarioSinAcuerdoFirmado();

    $this->artisan('resumen:diario --seco')->expectsOutputToContain('no se envió nada')->assertExitCode(0);

    Mail::assertNothingSent();
});
