<?php

use App\Models\Rol;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Seguridad\RutasConIdentidad;

function identidadAjenaPermitida(): array
{
    return require __DIR__.'/identidad-ajena-permitida.php';
}

// Una persona de cada rol, con lo suyo; `sufijo` marca lo privado para buscarlo en las respuestas.
function ladoDeIdentidad(string $sufijo): array
{
    foreach ([1 => 'comprador', 2 => 'tendero', 3 => 'domiciliario'] as $id => $nombre) {
        Rol::firstOrCreate(['rol_id' => $id], ['name' => $nombre, 'guard_name' => 'web']);
    }

    $comprador = User::factory()->create(['rol' => 1, 'name' => "Comprador {$sufijo}"]);
    $tendero = User::factory()->create(['rol' => 2, 'name' => "Tendero {$sufijo}"]);
    $repartidor = User::factory()->create(['rol' => 3, 'name' => "Repartidor {$sufijo}"]);

    $buyerId = DB::table('buyer')->insertGetId(['user_id' => $comprador->user_id, 'qualification' => 0, 'state' => 1], 'buyer_id');
    $ownerId = DB::table('owner')->insertGetId(['user_id' => $tendero->user_id, 'state' => 1], 'owner_id');
    $negocio = DB::table('business')->insertGetId(['name' => "Tienda {$sufijo}", 'qualification' => 0, 'state' => 1], 'busines_id');
    DB::table('owner_busines')->insert(['owner_id' => $ownerId, 'busines_id' => $negocio, 'state' => 1]);
    $ficha = DB::table('domiciliary')->insertGetId([
        'user_id' => $repartidor->user_id, 'available' => 1, 'document' => "doc-{$sufijo}", 'qualification' => 0, 'state' => 1,
    ], 'domiciliary_id');

    DB::table('user_address')->insert(['user_id' => $comprador->user_id, 'address' => "Calle secreta {$sufijo}", 'state' => 1]);
    DB::table('business_user_favorites')->insert(['user_id' => $comprador->user_id, 'busines_id' => $negocio]);
    DB::table('business_user_affiliations')->insert(['user_id' => $comprador->user_id, 'busines_id' => $negocio]);
    $chat = DB::table('chats')->insertGetId(['type' => 'private', 'busines_id' => $negocio], 'chat_id');
    DB::table('chat_participants')->insert([
        ['chat_id' => $chat, 'user_id' => $comprador->user_id, 'role_id' => 1],
        ['chat_id' => $chat, 'user_id' => $tendero->user_id, 'role_id' => 2],
    ]);
    DB::table('messages')->insert(['chat_id' => $chat, 'user_id' => $comprador->user_id, 'role_id' => 1, 'content' => "Mensaje secreto {$sufijo}"]);

    return [
        'usuarios' => ['comprador' => $comprador, 'tendero' => $tendero, 'repartidor' => $repartidor],
        'negocio' => $negocio,
        'tienda' => "Tienda {$sufijo}",
        'ficha' => $ficha,
        'buyer' => $buyerId,
        'marcas' => array_merge(
            [$comprador->email, $tendero->email, $repartidor->email, "Calle secreta {$sufijo}", "Mensaje secreto {$sufijo}"],
            [$comprador->phone, $tendero->phone, $repartidor->phone],
        ),
    ];
}

// Huella de todas las filas que cuelgan de B: si una petición de A la cambia, A tocó algo de B.
function huellaDe(array $b): string
{
    $ids = [
        'user_id' => array_map(fn ($u) => $u->user_id, array_values($b['usuarios'])),
        'busines_id' => [$b['negocio']],
        'business_id' => [$b['negocio']],
        'domiciliary_id' => [$b['ficha']],
        'buyer_id' => [$b['buyer']],
    ];
    $partes = [];

    foreach (Schema::getTableListing() as $tabla) {
        $tabla = (string) preg_replace('/^.*\./', '', $tabla);
        $columnas = Schema::getColumnListing($tabla);

        foreach ($ids as $columna => $valores) {
            if (in_array($columna, $columnas, true)) {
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
            fn ($rol) => [$a['usuarios'][$rol], $b['usuarios'][$rol]->user_id],
            ['comprador', 'tendero', 'repartidor'],
        ),
        'negocio' => [[$a['usuarios']['tendero'], $b['negocio']]],
        'ficha' => [[$a['usuarios']['repartidor'], $b['ficha']]],
        default => [],
    };
}

test('toda ruta que lee un identificador propio lo saca de la sesión o está en la lista de ajenos', function () {
    $permitidas = identidadAjenaPermitida();
    $faltan = [];

    foreach (RutasConIdentidad::todas() as $clave => ['ruta' => $ruta, 'campos' => $campos]) {
        foreach ($campos as $campo) {
            $cobertura = RutasConIdentidad::cobertura($ruta, $campo);
            $listada = isset($permitidas[$clave][$campo]);

            if ($listada || ($cobertura && $cobertura['modo'] !== 'ajeno')) {
                continue;
            }

            $faltan[] = "{$clave} lee `{$campo}`: ponle `sesion:` o justifícalo en identidad-ajena-permitida.php";
        }
    }

    expect($faltan)->toBe([]);
});

test('la lista de ajenos no guarda rutas ni campos que ya no existen, y cada uno dice por qué', function () {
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

    expect($sobran)->toBe([]);
    // Si el detector dejara de ver las rutas, la primera prueba pasaría sin probar nada.
    expect(count($rutas))->toBeGreaterThan(30);
});

test('con la sesión de A y el número de B, ninguna ruta devuelve ni toca lo de B', function () {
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
                $donde = "{$clave} `{$campo}` como {$quien->name}";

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

test('sin el campo, la ruta usa la cuenta y el negocio de la sesión', function () {
    $a = ladoDeIdentidad('Alfa');
    ladoDeIdentidad('Bravo');

    Sanctum::actingAs($a['usuarios']['comprador']);
    $this->postJson('/v1/users/addresses')->assertOk()->assertSee('Calle secreta Alfa')->assertDontSee('Bravo');
    $this->postJson('/v1/favorites/index')->assertOk()->assertSee('Tienda Alfa')->assertDontSee('Tienda Bravo');

    Sanctum::actingAs($a['usuarios']['tendero']);
    $this->postJson('/v1/businesses/affiliations/getAffiliatedUsers')->assertOk()
        ->assertSee($a['usuarios']['comprador']->email)->assertDontSee('Bravo');
});

test('un negocio en X-Negocio que no es suyo se rechaza, y el equipo sigue nombrando cualquiera', function () {
    $a = ladoDeIdentidad('Alfa');
    $b = ladoDeIdentidad('Bravo');

    Sanctum::actingAs($a['usuarios']['tendero']);
    $this->withHeader('X-Negocio', (string) $b['negocio'])
        ->postJson('/v1/orders/business')->assertForbidden();

    Rol::firstOrCreate(['rol_id' => 4], ['name' => 'admin', 'guard_name' => 'web']);
    Sanctum::actingAs(User::factory()->create(['rol' => 4]));
    $this->postJson('/v1/users/addresses', ['user_id' => $b['usuarios']['comprador']->user_id])
        ->assertOk()->assertSee('Calle secreta Bravo');
});
