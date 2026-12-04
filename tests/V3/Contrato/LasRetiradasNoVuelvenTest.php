<?php

declare(strict_types=1);

use App\Models\Chat\Chat;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// El congelado ya nota que una vuelva; esto nombra lo retirado y prueba que no se perdió nada.

test('ninguna de las 33 retiradas volvio al router', function () {
    $lista = json_decode(
        (string) file_get_contents(base_path('scripts/rutas-candidatas.json')),
        true,
    );

    $retiradas = [];
    foreach ($lista['grupos'] as $filas) {
        foreach ($filas as [$verbo, $uri]) {
            $retiradas[] = $verbo.' '.$uri;
        }
    }

    // Solo `grupos` es lo retirado; `pendientes` sigue vivo y llamarlo retirado sería mentir.
    expect($retiradas)->toHaveCount(33);

    $vivas = [];
    foreach (Route::getRoutes() as $ruta) {
        foreach (array_diff($ruta->methods(), ['HEAD']) as $verbo) {
            $vivas[] = $verbo.' '.$ruta->uri();
        }
    }

    expect(array_values(array_intersect($retiradas, $vivas)))->toBe([]);
});

test('el primer mensaje abre la conversacion, que es lo que hacia chats/create', function () {
    // Retirado chats/create, send-message es la única puerta: si exigiera chat_id, el chat no empieza.
    $comprador = Personas::con(1);
    $tendero = Personas::con(2);

    $antes = Chat::count();

    Sanctum::actingAs($comprador);

    $r = $this->postJson('/v1/chats/send-message', [
        'user_id' => $comprador->getKey(),
        'recipient_id' => $tendero->getKey(),
        'content' => '¿Tienes leche deslactosada?',
    ])->assertCreated();

    // La app necesita saber qué conversación nació para seguir leyéndola.
    expect(Chat::count())->toBe($antes + 1);
    expect($r->json('chat_id'))->toBe(Chat::query()->orderByDesc('id')->first()->chat_id);

    // Un «crear si no existe» que no encuentre el anterior parte el historial sin dar error.
    $this->postJson('/v1/chats/send-message', [
        'user_id' => $comprador->getKey(),
        'recipient_id' => $tendero->getKey(),
        'content' => 'Sí, de la que sea',
    ])->assertCreated();

    expect(Chat::count())->toBe($antes + 1);
});

test('de las categorias se puede seguir leyendo la lista, que es lo que pide la app', function () {
    // Se borró el grupo admin de categories-business al vaciarse: la lectura tiene que sobrevivir.
    Sanctum::actingAs(Personas::con(1));

    $this->getJson('/v1/categories-business/index')->assertOk();
});
