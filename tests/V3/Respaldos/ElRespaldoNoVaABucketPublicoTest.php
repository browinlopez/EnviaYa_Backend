<?php

declare(strict_types=1);

use App\Support\DestinoDelRespaldo;
use Spatie\Backup\Events\DumpingDatabase;
use Spatie\DbDumper\DbDumper;

// El disco «r2» sirve medios en público: una copia de la base ahí queda a la vista de cualquiera.
test('el .env.example NO recomienda el disco publico, que es de donde salio el error', function () {
    $plantilla = (string) file_get_contents(base_path('.env.example'));

    expect($plantilla)->not->toContain('BACKUP_DISK=r2'."\n");
    expect($plantilla)->not->toContain('BACKUP_DISK=r2 ');
    expect($plantilla)->toContain('r2_respaldos');
});

test('un disco con url aborta el respaldo', function () {
    config(['filesystems.disks.publico_de_prueba' => [
        'driver' => 'local',
        'root' => storage_path('app/publico_de_prueba'),
        'url' => 'https://medios.vecipaya.com',
    ]]);

    expect(fn () => DestinoDelRespaldo::comprobar(['publico_de_prueba']))
        ->toThrow(RuntimeException::class);
});

test('el mensaje dice cual es el disco bueno, porque el error es de nombre', function () {
    config(['filesystems.disks.r2' => [
        'driver' => 's3',
        'url' => 'https://medios.vecipaya.com',
    ]]);

    try {
        DestinoDelRespaldo::comprobar(['r2']);
        $this->fail('Tenía que lanzar.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())
            ->toContain('r2_respaldos')
            ->toContain('r2')
            ->toContain('https://medios.vecipaya.com');
    }
});

test('el disco de respaldos de verdad pasa, que es la otra mitad', function () {
    expect(config('filesystems.disks.r2_respaldos.url'))->toBeNull();

    DestinoDelRespaldo::comprobar(['r2_respaldos']);

    DestinoDelRespaldo::comprobar(['local']);

    expect(true)->toBeTrue();
});

test('la comprobacion esta ENGANCHADA al respaldo, no solo escrita', function () {
    config(['filesystems.disks.r2' => [
        'driver' => 's3',
        'url' => 'https://medios.vecipaya.com',
    ]]);
    config(['backup.backup.destination.disks' => ['r2']]);

    $volcador = new class extends DbDumper
    {
        public function dumpToFile(string $dumpFile): void {}
    };

    expect(fn () => event(new DumpingDatabase($volcador)))
        ->toThrow(RuntimeException::class);
});

test('con el disco bien puesto, el respaldo arranca', function () {
    config(['backup.backup.destination.disks' => ['r2_respaldos']]);

    $volcador = new class extends DbDumper
    {
        public function dumpToFile(string $dumpFile): void {}
    };

    event(new DumpingDatabase($volcador));

    expect(true)->toBeTrue();
});
