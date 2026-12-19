<?php

use App\Support\Alertas\Latido;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Spatie\Backup\BackupDestination\BackupDestination;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Events\BackupWasSuccessful;

// El transporte `array` guarda el correo tal como sale: `Mail::fake()` no ve los `Mail::raw`.
function alertasEnviadas(): array
{
    return array_map(fn ($m) => $m->getOriginalMessage(), Mail::mailer()->getSymfonyTransport()->messages()->all());
}

function asuntosDeAlertas(): array
{
    return array_map(fn ($m) => $m->getSubject(), alertasEnviadas());
}

function todoAlDia(): void
{
    Latido::marcar('respaldo-diario');
    Latido::marcar('respaldo-horario');
    Latido::marcar('prueba-de-restauracion');

    foreach (array_keys(config('alertas.barridos')) as $comando) {
        Latido::marcar($comando);
    }
}

beforeEach(function () {
    // Los avisos propios de spatie no son de esta prueba.
    Notification::fake();
    Mail::mailer()->getSymfonyTransport()->flush();
    config([
        'alertas.correo' => ['ops@vecipaya.test', 'gerencia@vecipaya.test'],
        'alertas.errores' => ['minutos' => 10, 'maximo' => 3],
        'services.bold.api_key' => '',
    ]);
    $this->travelTo(now()->startOfHour());
    todoAlDia();
});

it('con todo al día no manda nada y sale bien', function () {
    $this->artisan('alertas:revisar')->assertSuccessful();

    expect(alertasEnviadas())->toBe([]);
});

it('avisa a todo el equipo cuando el servidor responde muchos 5xx, y no lo repite en la vuelta siguiente', function () {
    Route::get('/__falla', fn () => abort(500));

    foreach (range(1, 3) as $i) {
        $this->getJson('/__falla')->assertStatus(500);
    }

    $this->artisan('alertas:revisar')->assertFailed();
    $this->artisan('alertas:revisar')->assertFailed();

    $correos = alertasEnviadas();
    expect($correos)->toHaveCount(1)
        ->and($correos[0]->getSubject())->toContain('Alerta: muchos errores del servidor')
        ->and(array_map(fn ($a) => $a->getAddress(), $correos[0]->getTo()))
        ->toBe(['ops@vecipaya.test', 'gerencia@vecipaya.test'])
        ->and($correos[0]->getTextBody())->toContain('3 errores 5xx')->toContain('Qué revisar');
});

it('manda «resuelto» cuando el problema se va', function () {
    Route::get('/__falla', fn () => abort(500));

    foreach (range(1, 3) as $i) {
        $this->getJson('/__falla');
    }

    $this->artisan('alertas:revisar');
    $this->travel(11)->minutes();
    todoAlDia();
    $this->artisan('alertas:revisar')->assertSuccessful();

    expect(asuntosDeAlertas())->toHaveCount(2)
        ->and(asuntosDeAlertas()[1])->toContain('Resuelto: muchos errores del servidor');
});

it('lo que sigue igual se recuerda una vez al día, no cada hora', function () {
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0,
        'reserved_at' => null, 'available_at' => time(), 'created_at' => time() - 30 * 60]);

    $this->artisan('alertas:revisar');
    foreach (range(1, 6) as $i) {
        $this->travel(3)->hours();
        todoAlDia();
        $this->artisan('alertas:revisar');
    }
    $this->travel(7)->hours();
    todoAlDia();
    $this->artisan('alertas:revisar');

    expect(asuntosDeAlertas())->toHaveCount(2)
        ->each->toContain('Alerta: la cola de trabajos está atascada');
});

it('varios problemas a la vez llegan en un solo correo', function () {
    $this->travel(16)->minutes();
    Latido::fallo('respaldo-diario', 'sin conexión al bucket');
    Latido::fallo('respaldo-horario', 'sin conexión al bucket');

    $this->artisan('alertas:revisar')->assertFailed();
    $this->travel(5)->minutes();
    $this->artisan('alertas:revisar')->assertFailed();

    $correos = alertasEnviadas();
    expect($correos)->toHaveCount(1)
        ->and($correos[0]->getSubject())->toContain('Estado de la operación: 3 nuevas')
        ->and($correos[0]->getTextBody())->toContain('== NUEVO ==')
        ->toContain('pedidos:recordar-programados')->toContain('sin conexión al bucket');
});

it('al arreglarse uno, el correo dice qué se resolvió y qué sigue', function () {
    $this->travel(16)->minutes();
    Latido::fallo('respaldo-diario', 'sin conexión al bucket');
    $this->artisan('alertas:revisar');

    $this->travel(1)->minutes();
    Latido::marcar('pedidos:recordar-programados');
    $this->artisan('alertas:revisar');

    $ultimo = alertasEnviadas()[1];
    expect($ultimo->getSubject())->toContain('1 sigue')->toContain('1 resuelta')
        ->and($ultimo->getTextBody())->toContain('== RESUELTO ==')->toContain('== SIGUE IGUAL ==');
});

it('avisa de los trabajos fallidos de la última hora', function () {
    foreach (range(1, 5) as $i) {
        DB::table('failed_jobs')->insert(['uuid' => "u{$i}", 'connection' => 'database', 'queue' => 'default',
            'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);
    }

    $this->artisan('alertas:revisar')->assertFailed();

    expect(alertasEnviadas()[0]->getTextBody())->toContain('Fallaron 5 trabajos en la última hora');
});

it('avisa cuando Bold lleva quince minutos sin responder y no cuando contesta', function () {
    config(['services.bold.api_key' => 'llave-de-prueba']);
    $estado = 503;
    Http::fake(function () use (&$estado) {
        return Http::response(['payload' => []], $estado);
    });

    // Las dos primeras vueltas caídas no avisan: Bold suele volver solo en minutos.
    $this->artisan('alertas:revisar')->assertSuccessful();
    $this->artisan('alertas:revisar')->assertSuccessful();
    expect(asuntosDeAlertas())->toBe([]);

    $this->artisan('alertas:revisar')->assertFailed();
    expect(asuntosDeAlertas()[0])->toContain('Alerta: Bold no responde');

    $estado = 200;
    $this->artisan('alertas:revisar')->assertSuccessful();
    expect(asuntosDeAlertas()[1])->toContain('Resuelto: Bold no responde');
});

it('avisa cuando falla la copia diaria y se resuelve con la siguiente buena', function () {
    event(new BackupHasFailed(new Exception('sin espacio en el bucket')));

    $this->artisan('alertas:revisar')->assertFailed();
    expect(alertasEnviadas()[0]->getTextBody())->toContain('sin espacio en el bucket');

    $this->travel(1)->minutes();
    Latido::marcar('respaldo-diario');
    $this->artisan('alertas:revisar')->assertSuccessful();
    expect(asuntosDeAlertas()[1])->toContain('Resuelto: falló la copia de seguridad diaria');
});

it('la copia diaria correcta deja el latido', function () {
    Latido::marcar('respaldo-diario');
    $this->travel(1)->hours();
    $destino = Mockery::mock(BackupDestination::class);

    event(new BackupWasSuccessful($destino));

    expect(Latido::ultimo('respaldo-diario')->equalTo(now()))->toBeTrue();
});

it('avisa cuando una tarea programada deja de terminar', function () {
    $this->travel(16)->minutes();
    Latido::marcar('pagos:vencer-cobros');
    Latido::marcar('pagos:consultar-devoluciones');

    $this->artisan('alertas:revisar')->assertFailed();

    expect(asuntosDeAlertas())->toHaveCount(1)
        ->and(asuntosDeAlertas()[0])->toContain('la tarea pedidos:recordar-programados no está corriendo');
});

it('sin latido previo cuenta desde la primera revisión y no avisa en falso', function () {
    cache()->flush();

    $this->artisan('alertas:revisar')->assertSuccessful();
    $this->travel(10)->minutes();
    $this->artisan('alertas:revisar')->assertSuccessful();

    expect(alertasEnviadas())->toBe([]);
});

it('sin ALERTAS_CORREO no manda nada y lo vuelve a intentar en la siguiente vuelta', function () {
    config(['alertas.correo' => []]);
    $this->travel(16)->minutes();
    todoAlDia();
    Latido::fallo('respaldo-diario', 'falló');

    $this->artisan('alertas:revisar')->assertFailed();
    expect(alertasEnviadas())->toBe([]);

    config(['alertas.correo' => ['ops@vecipaya.test']]);
    $this->artisan('alertas:revisar');
    expect(asuntosDeAlertas())->toHaveCount(1);
});

it('lee el latido aunque la caché lo devuelva como texto, como hace Redis', function () {
    Cache::forever('latido:pagos:vencer-cobros:ok', (string) now()->getTimestamp());

    expect(Latido::ultimo('pagos:vencer-cobros')?->equalTo(now()))->toBeTrue();
    $this->artisan('alertas:revisar')->assertSuccessful();
    expect(asuntosDeAlertas())->toBe([]);
});

it('un tropiezo de Bold que se arregla solo no manda ningún correo', function () {
    config(['services.bold.api_key' => 'llave-de-prueba']);
    $estado = 503;
    Http::fake(function () use (&$estado) {
        return Http::response(['payload' => []], $estado);
    });

    $this->artisan('alertas:revisar')->assertSuccessful();
    $estado = 200;
    $this->artisan('alertas:revisar')->assertSuccessful();
    $estado = 503;
    $this->artisan('alertas:revisar')->assertSuccessful();

    expect(asuntosDeAlertas())->toBe([]);
});

it('los avisos de respaldo llegan con su propio texto y no como correo de bienvenida', function () {
    $html = (string) (new MailMessage)->error()->subject('Copia fallida')
        ->line('La copia de seguridad falló: sin conexión al bucket.')->render();

    expect($html)->toContain('La copia de seguridad falló: sin conexión al bucket.')
        ->not->toContain('Bienvenido')
        ->not->toContain('Verificar mi cuenta');
});
