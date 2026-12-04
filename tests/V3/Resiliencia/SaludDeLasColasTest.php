<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

function encolarHace(int $minutos): void
{
    DB::table('jobs')->insert([
        'queue' => 'default', 'payload' => json_encode(['displayName' => 'App\\Jobs\\DePrueba', 'job' => 'x']),
        'attempts' => 0, 'reserved_at' => null, 'available_at' => time(), 'created_at' => time() - ($minutos * 60),
    ]);
}

/** @return list<mixed> */
function correosDeLaCola(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()->all();
}

beforeEach(function () {
    DB::table('jobs')->delete();
    DB::table('failed_jobs')->delete();
    config(['rendimiento.colas.minutos_de_espera' => 15, 'rendimiento.colas.maximo_esperando' => 500]);
});

it('con la cola vacía o al día sale bien y no avisa', function () {
    $this->artisan('colas:comprobar --avisar')->assertSuccessful();
    encolarHace(2);
    $this->artisan('colas:comprobar --avisar')->expectsOutputToContain('Las colas van al dia')->assertSuccessful();

    expect(correosDeLaCola())->toBeEmpty();
});

it('un trabajo viejo esperando falla la comprobación', function () {
    encolarHace(40);

    $this->artisan('colas:comprobar')->expectsOutputToContain('40 minutos esperando')->assertFailed();
});

it('un trabajo fallido también avisa, aunque la cola esté vacía', function () {
    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
        'payload' => json_encode(['displayName' => 'App\\Jobs\\DePrueba']), 'exception' => 'se agotó', 'failed_at' => now(),
    ]);

    $this->artisan('colas:comprobar')->expectsOutputToContain('failed_jobs')->assertFailed();
});

it('avisa por correo a una dirección de verdad, y sin --avisar no manda nada', function () {
    encolarHace(60);
    $this->artisan('colas:comprobar')->assertFailed();
    expect(correosDeLaCola())->toBeEmpty();

    $this->artisan('colas:comprobar --avisar')->assertFailed();
    $mensajes = correosDeLaCola();
    expect($mensajes)->toHaveCount(1);
    $correo = $mensajes[0]->getOriginalMessage();

    expect($correo->getTo()[0]->getAddress())->not->toContain('example.com')->toMatch('/^[^@\s]+@[^@\s]+\.[a-z]{2,}$/i')
        ->and($correo->getTextBody())->toContain('60');
});

it('el planificador lo corre a diario', function () {
    $tarea = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'colas:comprobar'));

    expect($tarea)->not->toBeNull();
});
