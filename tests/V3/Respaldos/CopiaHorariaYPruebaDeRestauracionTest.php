<?php

use App\Console\Commands\RespaldoHorario;
use App\Services\Respaldos\RevisionDeLaCopia;
use App\Support\Alertas\Latido;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

// El transporte `array` guarda el correo tal como sale: `Mail::fake()` no ve los `Mail::raw`.
function correosDeRespaldos(): array
{
    return array_map(fn ($m) => $m->getOriginalMessage(), Mail::mailer()->getSymfonyTransport()->messages()->all());
}

beforeEach(function () {
    Notification::fake();
    Mail::mailer()->getSymfonyTransport()->flush();
    Storage::fake('local');
    config([
        'alertas.correo' => ['ops@vecipaya.test'],
        'backup.backup.destination.disks' => ['local'],
    ]);
});

it('la copia horaria va a su propia carpeta', function () {
    expect(RespaldoHorario::nombre())->toBe(config('backup.backup.name').'-horario');
});

it('la copia horaria conserva 48 horas y nunca borra la más nueva', function () {
    $this->travelTo('2026-12-05 12:00:00');
    $carpeta = RespaldoHorario::nombre();

    foreach (['2026-12-05-11-15-00', '2026-12-03-13-15-00', '2026-12-03-11-15-00', '2026-12-01-11-15-00'] as $f) {
        Storage::disk('local')->put("{$carpeta}/{$f}.zip", 'x');
    }

    expect(RespaldoHorario::podar($carpeta))->toBe(2)
        ->and(Storage::disk('local')->exists("{$carpeta}/2026-12-03-13-15-00.zip"))->toBeTrue()
        ->and(Storage::disk('local')->exists("{$carpeta}/2026-12-03-11-15-00.zip"))->toBeFalse();
});

it('si la copia horaria falla lo anota para la alerta y sale con error', function () {
    config(['backup.backup.destination.disks' => ['disco-que-no-existe']]);

    $this->artisan('respaldos:horario')->assertFailed();

    expect(Latido::ultimoFallo('respaldo-horario'))->not->toBeNull();
});

it('la alerta avisa cuando falla la copia horaria', function () {
    Latido::fallo('respaldo-horario', 'sin conexión con el bucket');

    $this->artisan('alertas:revisar');

    $asuntos = array_map(fn ($m) => $m->getSubject(), correosDeRespaldos());
    expect(implode(' | ', $asuntos))->toContain('Alerta: falló la copia horaria de la base');
});

it('sin ninguna copia, la prueba de restauración falla y se lo dice al equipo', function () {
    $this->artisan('respaldos:probar-restauracion')->assertFailed();

    $correo = correosDeRespaldos()[0];
    expect($correo->getSubject())->toContain('Prueba de restauración: FALLÓ')
        ->and($correo->getTextBody())->toContain('No hay ninguna copia')
        ->and($correo->getTo()[0]->getAddress())->toBe('ops@vecipaya.test');
});

it('una copia sin volcado de la base no pasa la prueba', function () {
    $zip = storage_path('app/copia-sin-volcado.zip');
    $z = new ZipArchive;
    $z->open($zip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('README.md', 'sin base');
    $z->close();

    $this->artisan('respaldos:probar-restauracion', ['--archivo' => $zip, '--sin-correo' => true])
        ->expectsOutputToContain('db-dumps')
        ->assertFailed();

    @unlink($zip);
    expect(correosDeRespaldos())->toBe([]);
});

function copiaRestaurada(): Connection
{
    config(['database.connections.copia_prueba' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    DB::purge('copia_prueba');
    Schema::connection('copia_prueba')->create('orderssales', fn (Blueprint $t) => $t->increments('orderSales_id'));
    Schema::connection('copia_prueba')->create('payments', function (Blueprint $t) {
        $t->increments('id');
        $t->unsignedInteger('orderSales_id')->nullable();
    });
    config(['respaldos.prueba.tablas' => ['orderssales', 'payments'], 'respaldos.prueba.dinero' => ['orderssales'],
        'respaldos.prueba.huerfanos' => [['payments', 'orderSales_id', 'orderssales', 'orderSales_id']]]);

    return DB::connection('copia_prueba');
}

function fallosDeLaRevision(Connection $copia): array
{
    $r = (new RevisionDeLaCopia)->revisar($copia, DB::connection(), 'sqlite');

    return array_values(array_map(fn ($f) => $f[1], array_filter($r, fn ($f) => ! $f[0])));
}

it('una copia sana pasa la revisión', function () {
    expect(fallosDeLaRevision(copiaRestaurada()))->toBe([]);
});

it('la revisión ve una tabla que falta, dinero que no cuadra y líneas huérfanas', function () {
    $copia = copiaRestaurada();
    config(['respaldos.prueba.tablas' => ['orderssales', 'payments', 'settlements']]);
    $copia->table('orderssales')->insert(['orderSales_id' => 1]);
    $copia->table('payments')->insert(['orderSales_id' => 99]);

    $fallos = implode(' | ', fallosDeLaRevision($copia));

    expect($fallos)->toContain('Falta la tabla settlements')
        ->toContain('orderssales: 1 filas en la copia y 0 en la viva')
        ->toContain('payments tiene 1 filas que apuntan a un orderssales');
});
