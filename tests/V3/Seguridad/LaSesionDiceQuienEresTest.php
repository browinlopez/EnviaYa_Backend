<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Seguridad\RutasConIdentidad;

function identidadAjenaPermitida(): array
{
    return require __DIR__.'/identidad-ajena-permitida.php';
}

// Una persona de cada rol con lo suyo, creado por la API; `sufijo` marca lo privado para buscarlo.
function ladoDeIdentidad(string $sufijo): array
{
    [$tendero, $negocio] = Tiendas::conDueno(['name' => "Tienda {$sufijo}"]);
    $comprador = Personas::con(1);
    $repartidor = Personas::con(3);

    Sanctum::actingAs($comprador);
    test()->postJson('/v1/users/addresses/add', ['address' => "Calle secreta {$sufijo}"])->assertCreated();
    test()->postJson('/v1/favorites/toggle', ['busines_id' => $negocio->id])->assertSuccessful();
    test()->postJson('/v1/chats/send-message', ['recipient_id' => $tendero->getKey(), 'content' => "Mensaje secreto {$sufijo}"])
        ->assertCreated();
    app('auth')->forgetGuards();

    return [
        'usuarios' => ['comprador' => $comprador, 'tendero' => $tendero, 'repartidor' => $repartidor],
        'negocio' => (int) $negocio->id,
        'tienda' => "Tienda {$sufijo}",
        'ficha' => Flota::domiId($repartidor),
        'marcas' => [$comprador->email, $tendero->email, $repartidor->email, "Calle secreta {$sufijo}", "Mensaje secreto {$sufijo}"],
    ];
}

// Huella de las filas que cuelgan de B: si una petición de A la cambia, A tocó algo de B.
function huellaDe(array $b): string
{
    static $columnas = null;
    $columnas ??= collect(Schema::getTableListing())
        ->reject(fn ($t) => str_starts_with($t, 'audit.'))
        ->mapWithKeys(fn ($t) => [$t => Schema::getColumnListing($t)])
        ->all();
    $ids = [
        'user_id' => array_map(fn ($u) => (int) $u->getKey(), array_values($b['usuarios'])),
        'business_id' => [$b['negocio']],
        'courier_id' => [$b['ficha']],
    ];
    $partes = [];

    foreach ($columnas as $tabla => $suyas) {
        foreach ($ids as $columna => $valores) {
            if (in_array($columna, $suyas, true)) {
                $partes[$tabla.'.'.$columna] = DB::table($tabla)->whereIn($columna, $valores)->get()->toJson();
            }
        }
    }

    return md5(serialize($partes));
}

// Quién pide y qué número ajeno manda, según de dónde saca la ruta el identificador.
function intentosDeIdentidad(string $fuente, array $a, array $b): array
{
    return match ($fuente) {
        'cuenta' => array_map(
            fn ($rol) => [$a['usuarios'][$rol], (int) $b['usuarios'][$rol]->getKey()],
            ['comprador', 'tendero', 'repartidor'],
        ),
        'negocio' => [[$a['usuarios']['tendero'], $b['negocio']]],
        'ficha' => [[$a['usuarios']['repartidor'], $b['ficha']]],
        default => [],
    };
}

it('toda ruta que lee un identificador propio lo saca de la sesión o está en la lista de ajenos', function () {
    $permitidas = identidadAjenaPermitida();
    $faltan = [];

    foreach (RutasConIdentidad::todas() as $clave => ['ruta' => $ruta, 'campos' => $campos]) {
        foreach ($campos as $campo) {
            $cobertura = RutasConIdentidad::cobertura($ruta, $campo);

            if (isset($permitidas[$clave][$campo]) || ($cobertura && $cobertura['modo'] !== 'ajeno')) {
                continue;
            }

            $faltan[] = "{$clave} lee `{$campo}`: ponle `sesion:` o justifícalo en identidad-ajena-permitida.php";
        }
    }

    expect($faltan)->toBe([]);
});

it('la lista de ajenos no guarda rutas ni campos que ya no existen, y cada uno dice por qué', function () {
    $rutas = RutasConIdentidad::todas();
    $sobran = [];

    foreach (identidadAjenaPermitida() as $clave => $campos) {
        foreach ($campos as $campo => $razon) {
            if (! in_array($campo, $rutas[$clave]['campos'] ?? [], true)) {
                $sobran[] = "{$clave} `{$campo}`";
            }

            expect(trim($razon))->not->toBe('')->and($razon)->not->toContain("\n");
        }
    }

    // Si el detector dejara de ver las rutas, la primera prueba pasaría sin probar nada.
    expect($sobran)->toBe([])->and(count($rutas))->toBeGreaterThan(30);
});

it('con la sesión de A y el número de B, ninguna ruta devuelve ni toca lo de B', function () {
    $a = ladoDeIdentidad('Alfa');
    $b = ladoDeIdentidad('Bravo');
    $antes = huellaDe($b);
    $permitidas = identidadAjenaPermitida();
    $probadas = 0;

    foreach (RutasConIdentidad::todas() as $clave => ['ruta' => $ruta, 'campos' => $campos]) {
        foreach ($campos as $campo) {
            $cobertura = RutasConIdentidad::cobertura($ruta, $campo);

            if (isset($permitidas[$clave][$campo]) || ! $cobertura || $cobertura['modo'] === 'ajeno') {
                continue;
            }

            $metodo = $ruta->methods()[0];
            $uri = '/'.preg_replace('/\{[^}]+\}/', '999999', $ruta->uri());

            foreach (intentosDeIdentidad($cobertura['fuente'], $a, $b) as [$quien, $ajeno]) {
                app('auth')->forgetGuards();
                Sanctum::actingAs($quien);
                $respuesta = $metodo === 'GET'
                    ? $this->getJson($uri.'?'.http_build_query([$campo => $ajeno]))
                    : $this->json($metodo, $uri, [$campo => $ajeno]);
                $donde = "{$clave} `{$campo}` como usuario {$quien->getKey()}";

                if ($cobertura['modo'] === 'rechazar') {
                    expect($respuesta->status())->toBe(403, $donde);
                } else {
                    expect($respuesta->status())->toBeLessThan(500, $donde);

                    $marcas = $cobertura['fuente'] === 'negocio' ? [...$b['marcas'], $b['tienda']] : $b['marcas'];

                    foreach ($marcas as $marca) {
                        expect($respuesta->getContent())->not->toContain((string) $marca, $donde);
                    }
                }

                $probadas++;
            }
        }
    }

    expect(huellaDe($b))->toBe($antes)->and($probadas)->toBeGreaterThan(20);
});

it('sin el campo, la ruta usa la cuenta de la sesión', function () {
    $a = ladoDeIdentidad('Alfa');
    ladoDeIdentidad('Bravo');

    Sanctum::actingAs($a['usuarios']['comprador']);
    $this->postJson('/v1/users/addresses')->assertOk()->assertSee('Calle secreta Alfa')->assertDontSee('Bravo');
    $this->postJson('/v1/favorites/index')->assertOk()->assertSee('Tienda Alfa')->assertDontSee('Tienda Bravo');
    $this->postJson('/v1/chats/user-chats')->assertOk()->assertDontSee('Mensaje secreto Bravo');
});

it('un negocio en X-Negocio que no es suyo se rechaza, y el equipo sigue nombrando cualquiera', function () {
    $a = ladoDeIdentidad('Alfa');
    $b = ladoDeIdentidad('Bravo');

    Sanctum::actingAs($a['usuarios']['tendero']);
    $this->withHeader('X-Negocio', (string) $b['negocio'])->postJson('/v1/orders/business')->assertForbidden();

    Sanctum::actingAs(Personas::con(4));
    $this->postJson('/v1/users/addresses', ['user_id' => $b['usuarios']['comprador']->getKey()])
        ->assertOk()->assertSee('Calle secreta Bravo');
});
