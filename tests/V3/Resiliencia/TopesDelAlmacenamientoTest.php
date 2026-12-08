<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;

// Sin tope, un R2 que acepta y no contesta deja colgada la subida o la copia.
function discosDeObjetos(): array
{
    return array_filter(
        config('filesystems.disks'),
        fn ($d) => ($d['driver'] ?? null) === 's3'
    );
}

it('los tres discos de objetos declaran sus topes, y ninguno en cero', function () {
    $discos = discosDeObjetos();

    expect($discos)->not->toBeEmpty();

    $sinTope = [];

    foreach ($discos as $nombre => $config) {
        $topes = $config['http'] ?? null;

        if (! is_array($topes)) {
            $sinTope[] = $nombre.': no declara `http`';

            continue;
        }

        foreach (['connect_timeout', 'timeout'] as $cual) {
            if ((float) ($topes[$cual] ?? 0) <= 0) {
                $sinTope[] = $nombre.': '.$cual.' en cero o ausente, o sea sin tope';
            }
        }
    }

    expect($sinTope)->toBe([]);
});

it('el disco de las copias aguanta mas que el de los medios', function () {
    $medios = (float) config('filesystems.disks.r2.http.timeout');
    $respaldos = (float) config('filesystems.disks.r2_respaldos.http.timeout');

    expect($respaldos)->toBeGreaterThan($medios);
});

it('respeta el tope contra un servidor que acepta y no contesta nunca', function () {
    $servidor = @stream_socket_server('tcp://127.0.0.1:0', $errno, $error);

    if ($servidor === false) {
        $this->markTestSkipped('No se pudo abrir un socket local: '.$error);
    }

    $puerto = (int) explode(':', stream_socket_get_name($servidor, false))[1];

    Config::set('filesystems.disks.sonda', [
        'driver' => 's3',
        'key' => 'sin-valor',
        'secret' => 'sin-valor',
        'region' => 'auto',
        'bucket' => 'sonda',
        'endpoint' => 'http://127.0.0.1:'.$puerto,
        'use_path_style_endpoint' => true,
        'throw' => false,
        'report' => false,
        'retries' => 0,
        'http' => ['connect_timeout' => 1, 'timeout' => 1],
    ]);

    Storage::forgetDisk('sonda');

    $empezo = microtime(true);

    try {
        Storage::disk('sonda')->put('sonda.txt', 'hola');
    } catch (Throwable $e) {
    }

    $tardo = microtime(true) - $empezo;

    fclose($servidor);

    expect($tardo)->toBeLessThan(8.0);
});
