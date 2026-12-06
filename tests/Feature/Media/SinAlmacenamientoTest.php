<?php

declare(strict_types=1);

use App\Services\BusinessMediaService;
use App\Services\MediaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

// El domiciliario veía `R2_ACCESS_KEY_ID…` al subir un archivo sin almacenamiento configurado.
const MENSAJE_SIN_ALMACENAMIENTO = 'No pudimos guardar el archivo. Intenta de nuevo más tarde.';

beforeEach(function () {
    Config::set('filesystems.disks.r2.key', '');
    Config::set('filesystems.disks.r2.secret', '');
    Config::set('filesystems.disks.r2.endpoint', '');
    Log::spy();
});

function fallaSinNombresDeVariables(Closure $subir): void
{
    try {
        $subir();
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe(MENSAJE_SIN_ALMACENAMIENTO);
        Log::shouldHaveReceived('error')
            ->withArgs(fn ($mensaje) => str_contains($mensaje, 'R2_ACCESS_KEY_ID'))
            ->once();

        return;
    }

    test()->fail('La subida sin almacenamiento tenía que fallar.');
}

it('la subida de un medio sin almacenamiento le habla claro al usuario', function () {
    fallaSinNombresDeVariables(fn () => app(MediaService::class)->subir(
        'domiciliarios', 1, 'Prueba', UploadedFile::fake()->create('cedula.pdf', 10), 'documentos',
    ));
});

it('el documento generado sin almacenamiento le habla claro al usuario', function () {
    fallaSinNombresDeVariables(fn () => app(MediaService::class)->guardarContenido(
        'domiciliarios', 1, 'Prueba', '%PDF', 'contrato.pdf', 'application/pdf',
    ));
});

it('el archivo del negocio sin almacenamiento le habla claro al usuario', function () {
    $negocio = (object) ['busines_id' => 1, 'business_id' => 1, 'name' => 'Prueba'];

    fallaSinNombresDeVariables(fn () => app(BusinessMediaService::class)->subir(
        $negocio, UploadedFile::fake()->create('logo.png', 10), 'logo',
    ));
});
