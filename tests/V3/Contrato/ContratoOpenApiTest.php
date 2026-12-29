<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

// --revisar solo ve que fichero y router coinciden; esto vigila que el generador no enmudezca.
function contratoOpenApi(): array
{
    $ruta = base_path('docs/laravel-12/openapi.json');

    expect(is_file($ruta))->toBeTrue('No existe docs/laravel-12/openapi.json: php scripts/openapi.php');

    return (array) json_decode((string) file_get_contents($ruta), true, 512, JSON_THROW_ON_ERROR);
}

/** @return list<array{string, string, array<string, mixed>}> */
function operacionesDelContrato(): array
{
    $fuera = [];

    foreach ((array) (contratoOpenApi()['paths'] ?? []) as $ruta => $verbos) {
        foreach ((array) $verbos as $verbo => $op) {
            $fuera[] = [(string) $ruta, strtoupper((string) $verbo), (array) $op];
        }
    }

    return $fuera;
}

it('el contrato tiene una operacion por cada ruta de v1, ni una menos', function () {
    // Contra el router y no un número escrito: retirar rutas no obliga a tocar la prueba.
    $enElRouter = [];

    foreach (Route::getRoutes() as $r) {
        if (! str_starts_with($r->uri(), 'v1/')) {
            continue;
        }

        foreach (array_diff($r->methods(), ['HEAD']) as $verbo) {
            $enElRouter[] = $verbo.' /'.$r->uri();
        }
    }

    $enElContrato = array_map(
        fn (array $o) => $o[1].' '.$o[0],
        operacionesDelContrato(),
    );

    sort($enElRouter);
    sort($enElContrato);

    expect($enElContrato)->toBe($enElRouter);
});

it('toda operacion dice de que middleware depende, que aqui ES el permiso', function () {
    // La autorización va por middleware: x-middleware es lo único que dice quién puede llamar.
    $sinMiddleware = [];

    foreach (operacionesDelContrato() as [$ruta, $verbo, $op]) {
        if (! isset($op['x-middleware']) || ! is_array($op['x-middleware']) || $op['x-middleware'] === []) {
            $sinMiddleware[] = $verbo.' '.$ruta;
        }
    }

    expect($sinMiddleware)->toBe([]);
});

it('el generador sigue extrayendo esquemas, y no solo URLs', function () {
    $ops = operacionesDelContrato();

    $conBearer = 0;
    $publicas = 0;
    $conCuerpo = 0;
    $escrituras = 0;
    $cuerpoSinDocumentar = 0;

    foreach ($ops as [, $verbo, $op]) {
        ($op['security'] ?? []) !== [] ? $conBearer++ : $publicas++;

        if (in_array($verbo, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $escrituras++;

            if (isset($op['requestBody'])) {
                $conCuerpo++;
            } elseif (isset($op['x-cuerpo'])) {
                $cuerpoSinDocumentar++;
            }
        }
    }

    // Mínimos por debajo de lo medido: una ruta nueva no debe poner esto rojo.
    expect($conBearer)->toBeGreaterThanOrEqual(250);
    expect($conCuerpo)->toBeGreaterThanOrEqual(90);
    expect($escrituras)->toBeGreaterThanOrEqual(150);

    // Escritura sin esquema ni aviso afirmaría que no acepta cuerpo, y varios DELETE sí lo llevan.
    expect($conCuerpo + $cuerpoSinDocumentar)->toBe($escrituras);

    // Exacta a propósito: lo público nuevo se mira dos veces (23.ª y 24.ª: el formulario de la visita).
    expect($publicas)->toBe(24);
});

it('lo que el contrato promete de una ruta concreta es lo que el router tiene', function () {
    // De punta a punta: los conteos pasarían con los datos mezclados entre operaciones.

    // 1. Una con `FormRequest`: el cuerpo tiene que estar descrito.
    $conCuerpo = contratoOpenApi()['paths']['/v1/admin/areas']['post'] ?? null;

    expect($conCuerpo)->not->toBeNull();
    expect($conCuerpo['security'])->toBe([['bearerAuth' => []]]);
    expect($conCuerpo['x-middleware'])->toContain('auth:sanctum');

    $esquema = $conCuerpo['requestBody']['content']['application/json']['schema'];
    expect($esquema['properties'])->toHaveKey('name');
    expect($esquema['required'])->toContain('name');
    expect($conCuerpo['x-form-request'])->toContain('Request');

    // 2. Y una con respuesta congelada: la forma y EL ESTADO.
    $conRespuesta = contratoOpenApi()['paths']['/v1/orders/orders']['post'] ?? null;

    expect($conRespuesta)->not->toBeNull();

    // PHP vuelve int las claves numéricas: comparar con '201' fallaría con el 201 presente.
    expect(array_keys($conRespuesta['responses']))->toContain(201);
    expect($conRespuesta['responses']['201']['content']['application/json']['schema']['properties'])
        ->toHaveKey('order');

    // Una lectura por POST contesta 200: el código sale de la forma congelada, no del verbo.
    $lectura = contratoOpenApi()['paths']['/v1/orders/business']['post'] ?? null;

    expect($lectura)->not->toBeNull();
    expect(array_keys($lectura['responses']))->toContain(200);
    expect(array_keys($lectura['responses']))->not->toContain(201);
});
