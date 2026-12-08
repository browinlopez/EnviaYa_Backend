<?php

declare(strict_types=1);

use App\Models\Invoice\Invoice;
use App\Services\ContratoService;
use App\Services\FacturaService;
use App\Support\DatosDelEmisor;
use Illuminate\Support\Facades\Log;
use Spatie\Backup\Listeners\EncryptBackupArchive;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Una variable vacía no rompe nada al arrancar: sale mal en un papel o una copia semanas después.
beforeEach(function () {
    config()->set('services.contrato.nit', '901234567-8');
    config()->set('services.contrato.representante', 'Quien Firma Perez');
    config()->set('services.contrato.representante_cc', '1234567890');
    config()->set('alertas.correo', ['ops@vecipaya.test']);
});

function alguienQueFirma(): object
{
    return (object) [
        'name' => 'Repartidor De Prueba',
        'document' => '1098765432',
        'user_id' => 1,
        'domiciliary_id' => 1,
    ];
}

it('dice QUE variable falta, no solo que falta algo', function () {
    expect(DatosDelEmisor::faltantes())->toBe([])
        ->and(DatosDelEmisor::completos())->toBeTrue();

    config()->set('services.contrato.nit', '');
    config()->set('services.contrato.representante_cc', '   ');

    expect(DatosDelEmisor::faltantes())
        ->toBe(['CONTRATO_NIT', 'CONTRATO_REPRESENTANTE_CC'])
        ->and(DatosDelEmisor::completos())->toBeFalse();
});

it('un espacio en blanco no cuenta como puesto', function () {
    config()->set('services.contrato.representante', "\t \n");

    expect(DatosDelEmisor::faltantes())->toContain('CONTRATO_REPRESENTANTE');
});

it('un acuerdo sin el NIT de quien lo firma deja rastro en el registro', function () {
    Log::spy();
    app(ContratoService::class)->comoTexto(alguienQueFirma());
    Log::shouldNotHaveReceived('warning');

    config()->set('services.contrato.nit', '');

    Log::spy();
    app(ContratoService::class)->comoTexto(alguienQueFirma());

    Log::shouldHaveReceived('warning')->withArgs(
        fn (string $mensaje, array $contexto) => str_contains($mensaje, 'datos del emisor incompletos')
            && $contexto['faltan'] === ['CONTRATO_NIT (NIT de la empresa que firma)']
            && $contexto['documento'] === '1098765432',
    )->once();
});

it('el acuerdo se sigue emitiendo: avisar no es bloquear', function () {
    config()->set('services.contrato.nit', '');
    config()->set('services.contrato.representante', '');
    config()->set('services.contrato.representante_cc', '');

    $bloques = app(ContratoService::class)->comoTexto(alguienQueFirma());

    expect($bloques)->not->toBeEmpty();
});

it('el comprobante avisa del NIT y NO del representante, que no sale en el papel', function () {
    $e = Pedidos::armar();
    $venta = Flota::despachado($e);
    Flota::entregar($e, $venta, $e->domi);

    $factura = Invoice::query()->where('sale_id', $venta)->firstOrFail();

    config()->set('services.contrato.representante', '');
    config()->set('services.contrato.representante_cc', '');

    Log::spy();
    app(FacturaService::class)->pdf($factura);
    Log::shouldNotHaveReceived('warning');

    config()->set('services.contrato.nit', '');

    Log::spy();
    app(FacturaService::class)->pdf($factura);

    Log::shouldHaveReceived('warning')->withArgs(
        fn (string $mensaje, array $contexto) => str_contains($mensaje, 'sin el NIT')
            && $contexto['faltan'] === ['CONTRATO_NIT (NIT de la empresa que firma)'],
    )->once();
});

it('el remitente del esqueleto se nombra y el de verdad no', function () {
    configuracionSana();
    config()->set('mail.from.address', 'hello@example.com');

    $this->artisan('configuracion:comprobar')
        ->expectsOutputToContain('esqueleto de Laravel')
        ->assertExitCode(1);
});

it('la clave de respaldo en blanco no es lo mismo que no tenerla', function () {
    config()->set('backup.backup.password', null);

    expect(EncryptBackupArchive::shouldEncrypt())->toBeFalse();

    config()->set('backup.backup.password', '');

    expect(EncryptBackupArchive::shouldEncrypt())->toBeTrue();
});

it('el comando distingue la clave de respaldo ausente de la vacia', function () {
    configuracionSana();
    config()->set('backup.backup.password', '');

    $this->artisan('configuracion:comprobar')
        ->expectsOutputToContain('PUESTA Y VAC')
        ->assertExitCode(1);
});

it('la clave de respaldo ausente se nombra, pero por lo que de verdad pasa', function () {
    configuracionSana();
    config()->set('backup.backup.password', null);

    $this->artisan('configuracion:comprobar')
        ->expectsOutputToContain('sin poner')
        ->assertExitCode(1);
});

it('configuracion:comprobar falla y nombra cada cosa que esta mal', function () {
    configuracionSana();
    config()->set('services.contrato.nit', '');
    config()->set('filesystems.disks.r2.url', 'https://pub-algo.r2.dev');
    config()->set('backup.backup.password', null);
    config()->set('mail.from.address', 'hello@example.com');

    $this->artisan('configuracion:comprobar')
        ->expectsOutputToContain('CONTRATO_NIT')
        ->expectsOutputToContain('R2_PUBLIC_URL')
        ->expectsOutputToContain('BACKUP_ARCHIVE_PASSWORD')
        ->expectsOutputToContain('MAIL_FROM_ADDRESS')
        ->assertExitCode(1);
});

it('configuracion:comprobar pasa cuando todo esta en su sitio', function () {
    configuracionSana();

    $this->artisan('configuracion:comprobar')
        ->expectsOutputToContain('Nada que arreglar')
        ->assertExitCode(0);
});

function configuracionSana(): void
{
    config()->set('filesystems.disks.r2.url', 'https://medios.vecipaya.com');
    config()->set('backup.backup.password', 'una-clave-de-verdad');
    config()->set('mail.from.address', 'gerencia@vecipaya.com');
    config()->set('services.bold.entorno', 'produccion');
}

it('en un entorno que no es production, BOLD_ENTORNO=prueba esta bien', function () {
    configuracionSana();
    config()->set('services.bold.entorno', 'prueba');

    expect(app()->environment('production'))->toBeFalse();

    $this->artisan('configuracion:comprobar')
        ->expectsOutputToContain('Nada que arreglar')
        ->assertExitCode(0);
});

it('en production, BOLD_ENTORNO=prueba se nombra y dice por que', function () {
    configuracionSana();
    config()->set('services.bold.entorno', 'prueba');

    app()->detectEnvironment(fn () => 'production');

    $this->artisan('configuracion:comprobar')
        ->expectsOutputToContain('BOLD_ENTORNO')
        ->expectsOutputToContain('webhooks/bold')
        ->assertExitCode(1);
});

function mirasAlDiscoDelContenedor(string $carpeta): array
{
    $sitios = [];

    /** @var SplFileInfo $fichero */
    foreach (
        new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($carpeta, FilesystemIterator::SKIP_DOTS)
        ) as $fichero
    ) {
        if ($fichero->getExtension() !== 'php') {
            continue;
        }

        foreach (file($fichero->getPathname()) as $n => $linea) {
            if (str_contains($linea, "Storage::disk('public')")) {
                $sitios[] = basename($fichero->getPathname()).':'.($n + 1);
            }
        }
    }

    sort($sitios);

    return $sitios;
}

it('ningun modelo construye URLs mirando el disco local del contenedor', function () {
    $control = sys_get_temp_dir().'/control-disco-'.bin2hex(random_bytes(4));
    mkdir($control.'/Anidado', 0777, true);

    file_put_contents(
        $control.'/Anidado/Sospechoso.php',
        "<?php\n\nclass X\n{\n    // Storage::disk('public')->exists(\$x);\n}\n",
    );
    file_put_contents($control.'/NoEsPhp.txt', "Storage::disk('public')\n");

    try {
        expect(mirasAlDiscoDelContenedor($control))
            ->toBe(['Sospechoso.php:5']);
    } finally {
        @unlink($control.'/Anidado/Sospechoso.php');
        @unlink($control.'/NoEsPhp.txt');
        @rmdir($control.'/Anidado');
        @rmdir($control);
    }

    expect(mirasAlDiscoDelContenedor(app_path('Models')))->toBe([]);
});

it('avisa cuando ALERTAS_CORREO está vacía y las alertas no le llegarían a nadie', function () {
    config()->set('alertas.correo', []);

    $this->artisan('configuracion:comprobar')->expectsOutputToContain('ALERTAS_CORREO');
});
