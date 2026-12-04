<?php

use App\Models\Domiciliary;
use App\Services\BusinessMediaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// Un 422 dice que el cliente se equivocó: una avería ajena no puede salir así ni morir sin Sentry.

// Mira el argumento de response()->json y no el bloque: el mensaje al registro no es una fuga.
function fugasDeExcepcion(string $codigo): array
{
    $cerrar = function (string $t, int $i, string $abre, string $cierra): string {
        $nivel = 0;
        for ($j = $i, $n = strlen($t); $j < $n; $j++) {
            if ($t[$j] === $abre) {
                $nivel++;
            } elseif ($t[$j] === $cierra) {
                $nivel--;
                if ($nivel === 0) {
                    return substr($t, $i, $j - $i + 1);
                }
            }
        }

        return '';
    };

    $fuera = [];

    preg_match_all('/catch \([^)]*Throwable[^)]*\)\s*\{/', $codigo, $_, PREG_OFFSET_CAPTURE);

    foreach ($_[0] as [$texto, $donde]) {
        $abre = strpos($codigo, '{', $donde + strlen($texto) - 1);
        if ($abre === false) {
            continue;
        }

        $bloque = $cerrar($codigo, $abre, '{', '}');

        preg_match_all('/response\(\)\s*->\s*json\s*\(/', $bloque, $jsons, PREG_OFFSET_CAPTURE);

        foreach ($jsons[0] as [$t2, $d2]) {
            $argumentos = $cerrar($bloque, $d2 + strlen($t2) - 1, '(', ')');

            if (str_contains($argumentos, 'getMessage()')) {
                $fuera[] = substr_count(substr($codigo, 0, $donde), "\n") + 1;
                break;
            }
        }
    }

    return $fuera;
}

function logoConR2Simulado(): void
{
    config([
        'filesystems.disks.r2.key' => 'prueba',
        'filesystems.disks.r2.secret' => 'prueba',
        'filesystems.disks.r2.endpoint' => 'https://r2.prueba',
        'filesystems.disks.r2.url' => 'https://archivos.prueba',
    ]);
    Storage::fake('r2');

    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);
}

it('ningun catch de app/ manda el mensaje de la excepcion al cliente', function () {
    // Control: la prueba afirma una ausencia, así que primero el detector tiene que ver una fuga.
    $conFuga = <<<'PHP'
        try {
            $x = algo();
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        PHP;

    expect(fugasDeExcepcion($conFuga))->toHaveCount(1, 'El detector no ve una fuga evidente');

    $sinFuga = <<<'PHP'
        try {
            $x = algo();
        } catch (\Throwable $e) {
            Log::error('No se pudo', ['excepcion' => $e->getMessage()]);

            return response()->json(['message' => 'No pudimos ahora mismo. Intenta luego.'], 503);
        }
        PHP;

    expect(fugasDeExcepcion($sinFuga))->toBe([], 'El detector confunde el registro con la respuesta');

    $fugas = [];

    $ficheros = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path()));

    foreach ($ficheros as $fichero) {
        if ($fichero->isDir() || $fichero->getExtension() !== 'php') {
            continue;
        }

        $relativo = str_replace('\\', '/', substr($fichero->getPathname(), strlen(base_path()) + 1));

        foreach (fugasDeExcepcion((string) file_get_contents($fichero->getPathname())) as $linea) {
            $fugas[] = $relativo.':'.$linea;
        }
    }

    sort($fugas);

    // Contra la lista vacía y no toBeEmpty(): el fallo nombra el fichero y la línea.
    expect($fugas)->toBe([]);
});

it('el fallo que el servicio SI anuncia sigue saliendo como 422, con su mensaje', function () {
    logoConR2Simulado();

    $medios = Mockery::mock(BusinessMediaService::class);
    $medios->shouldReceive('configurado')->andReturn(true);
    $medios->shouldReceive('subir')
        ->andThrow(new RuntimeException('El archivo supera los 8 MB permitidos.'));
    app()->instance(BusinessMediaService::class, $medios);

    $this->post('/v1/negocio/me/logo', [
        'logo' => UploadedFile::fake()->image('logo.png', 400, 400),
    ], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('message', 'No se pudo guardar el logo. El archivo supera los 8 MB permitidos.');
});

it('un fallo que el servicio NO anuncia ya no sale como 422: sube', function () {
    logoConR2Simulado();

    // LogicException no es RuntimeException: es lo que el servicio no lanza a propósito.
    $medios = Mockery::mock(BusinessMediaService::class);
    $medios->shouldReceive('configurado')->andReturn(true);
    $medios->shouldReceive('subir')->andThrow(new LogicException('averia de prueba'));
    app()->instance(BusinessMediaService::class, $medios);

    $this->withoutExceptionHandling()->post('/v1/negocio/me/logo', [
        'logo' => UploadedFile::fake()->image('logo.png', 400, 400),
    ], ['Accept' => 'application/json']);
})->throws(LogicException::class, 'averia de prueba');

it('dar de alta un repartidor sin mandar state no revienta, y queda activo', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema']));

    $this->postJson('/v1/domiciliaries/createDomiciliary', [
        'name' => 'Repartidor Sin Estado',
        'email' => 'sin.estado@prueba.test',
        'password' => 'secreta123',
    ])->assertOk();

    $usuario = DB::table('users')->where('email', 'sin.estado@prueba.test')->first();

    // Se afirma lo guardado y no solo el 200: un state nulo era un 500 en producción.
    expect($usuario)->not->toBeNull()
        ->and((int) $usuario->status)->toBe(1)
        ->and((int) DB::table('couriers')->where('user_id', $usuario->id)->value('status'))
        ->toBe(1);
});

it('el alta de domiciliario sigue revirtiendo cuando algo se rompe por dentro', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema']));

    // El catch sigue atrapando Throwable por el rollBack: lo que se defiende es que no quede a medias.
    Domiciliary::created(function () {
        throw new LogicException('averia dentro de la transaccion');
    });

    $subio = false;

    try {
        $this->withoutExceptionHandling()->postJson('/v1/domiciliaries/createDomiciliary', [
            'name' => 'Repartidor Nuevo',
            'email' => 'repartidor.nuevo@prueba.test',
            'password' => 'secreta123',
            'phone' => '3001234567',
        ]);
    } catch (LogicException $e) {
        $subio = true;
    }

    expect($subio)->toBeTrue('La excepcion no subio: se la quedo el catch')
        ->and(DB::table('users')->where('email', 'repartidor.nuevo@prueba.test')->exists())
        ->toBeFalse('Quedo un usuario a medias: la reversion se perdio');
});
