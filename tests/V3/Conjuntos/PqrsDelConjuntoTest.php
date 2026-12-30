<?php

declare(strict_types=1);

use App\Jobs\AvisarAlConjunto;
use App\Models\Operacion\Pqrs;
use App\Services\Conjuntos\ModulosDelConjunto;
use App\Services\Identidad\BajaDeLaCuenta;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;

// Lo del edificio se queda en el edificio: ni VeciPa'Ya, ni el celador, ni otro vecino.
beforeEach(function () {
    Queue::fake();
    config(['filesystems.disks.r2.key' => 'prueba']);
    Storage::fake('r2');
    Storage::disk('r2')->buildTemporaryUrlsUsing(fn ($ruta) => "https://fotos.test/{$ruta}");
});

const UN_CASO = ['type' => 'queja', 'subject' => 'Ruido en la 101', 'description' => 'Hay ruido después de las once.'];

function conModulo(string $modulo): Conjunto
{
    $c = Conjunto::armar();
    app(ModulosDelConjunto::class)->cambiar($c->id, $modulo, true, (int) $c->dueno->getKey());

    return $c;
}

it('el vecino escribe, la administración responde y no se cierra sin respuesta', function () {
    $c = conModulo('pqrs');
    Sanctum::actingAs($ana = $c->vecino('1', '101'));
    $r = $this->postJson('/v1/mi-conjunto/casos', UN_CASO)->assertCreated()->assertJsonPath('code', 'ADM-'.now()->year.'-0001');
    $id = $r->json('id');
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'caso_por_responder' && $j->vecinos === [(int) $c->dueno->getKey()]);

    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/casos')->assertOk()->assertJsonPath('cifras.recibido', 1)->assertJsonPath('data.0.waiting', true);
    $this->postJson("/v1/conjunto/casos/{$id}/estado", ['estado' => 'cerrado'])->assertStatus(409);
    $this->postJson("/v1/conjunto/casos/{$id}/estado", ['estado' => 'resuelto'])->assertStatus(409);
    $this->postJson("/v1/conjunto/casos/{$id}/responder", ['body' => 'Ya hablamos con ellos.', 'estado' => 'resuelto'])->assertOk();
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'caso_del_conjunto' && $j->vecinos === [(int) $ana->getKey()]);
    $this->getJson('/v1/conjunto/casos?estado=recibido')->assertOk()->assertJsonCount(0, 'data');

    // Contestar uno resuelto lo abre; cerrado ya no recibe mensajes.
    Sanctum::actingAs($ana);
    $this->postJson("/v1/mi-conjunto/casos/{$id}/mensajes", ['body' => 'Sigue igual.'])->assertCreated()->assertJsonPath('status', 'en_gestion');
    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/casos')->assertJsonPath('data.0.waiting', true);
    $this->postJson("/v1/conjunto/casos/{$id}/estado", ['estado' => 'cerrado'])->assertOk();
    $this->postJson("/v1/conjunto/casos/{$id}/responder", ['body' => 'Otra cosa'])->assertStatus(409);
    Sanctum::actingAs($ana);
    $this->postJson("/v1/mi-conjunto/casos/{$id}/mensajes", ['body' => 'Hola'])->assertStatus(409);
    $this->getJson("/v1/mi-conjunto/casos/{$id}")->assertOk()->assertJsonCount(2, 'data.messages')->assertJsonPath('data.messages.0.from_admin', true);
    expect(fn () => DB::transaction(fn () => DB::table('complex_cases')->where('id', $id)->update(['answered_at' => null])))->toThrow(PDOException::class);
});

it('un caso no lo ve otro vecino, otro conjunto, el celador ni el equipo de VeciPa Ya; y al revés tampoco', function () {
    $c = conModulo('pqrs');
    $otro = conModulo('pqrs');
    $ana = $c->vecino('1', '101');
    $deSuCasa = $c->vecino('1', '101');
    Sanctum::actingAs($ana);
    $id = $this->postJson('/v1/mi-conjunto/casos', UN_CASO)->assertCreated()->json('id');
    $radicado = $this->postJson('/v1/ayuda', UN_CASO)->assertCreated()->json('code');
    $this->getJson('/v1/mi-conjunto/casos')->assertJsonCount(1, 'data');

    Sanctum::actingAs($deSuCasa);
    $this->getJson('/v1/mi-conjunto/casos')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/v1/mi-conjunto/casos/{$id}")->assertNotFound();
    $this->postJson("/v1/mi-conjunto/casos/{$id}/mensajes", ['body' => 'x'])->assertNotFound();

    Sanctum::actingAs($otro->dueno);
    $this->getJson('/v1/conjunto/casos')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/v1/conjunto/casos/{$id}")->assertNotFound();
    $this->postJson("/v1/conjunto/casos/{$id}/responder", ['body' => 'x'])->assertNotFound();
    $this->postJson("/v1/conjunto/casos/{$id}/estado", ['estado' => 'en_gestion'])->assertNotFound();

    $c->enTurno();
    $this->getJson('/v1/conjunto/casos')->assertForbidden();
    $this->getJson("/v1/conjunto/casos/{$id}")->assertForbidden();
    $this->getJson('/v1/conjunto/me')->assertOk()->assertJsonMissingPath('permissions.pqrs');

    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/casos')->assertJsonCount(1, 'data')->assertJsonMissing(['code' => $radicado]);
    expect(Pqrs::where('user_id', $ana->getKey())->count())->toBe(1);
});

it('sin residencia confirmada o con el módulo apagado nadie le escribe a la administración', function () {
    $c = conModulo('pqrs');
    $sinModulo = Conjunto::armar();
    foreach ([Personas::con(1), $c->vecino('1', '101', confirmado: false), $sinModulo->vecino('1', '101')] as $quien) {
        Sanctum::actingAs($quien);
        $this->postJson('/v1/mi-conjunto/casos', UN_CASO)->assertForbidden();
        $this->getJson('/v1/mi-conjunto/casos')->assertForbidden();
    }
    Sanctum::actingAs($sinModulo->dueno);
    $this->getJson('/v1/conjunto/casos')->assertForbidden()->assertJsonPath('reason', 'modulo_apagado');
});

it('las fotos son privadas, máximo tres, y se borran 90 días después; el caso, a los dos años', function () {
    $c = conModulo('pqrs');
    Sanctum::actingAs($c->vecino('1', '101'));
    $foto = fn () => UploadedFile::fake()->createWithContent('f.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    $this->post('/v1/mi-conjunto/casos', UN_CASO + ['photos' => [$foto(), $foto(), $foto(), $foto()]], ['Accept' => 'application/json'])->assertStatus(422);
    $id = $this->post('/v1/mi-conjunto/casos', UN_CASO + ['photos' => [$foto(), $foto()]], ['Accept' => 'application/json'])->assertCreated()->json('id');
    $this->post('/v1/ayuda', UN_CASO + ['photos' => [$foto()]], ['Accept' => 'application/json'])->assertCreated();
    $this->getJson("/v1/mi-conjunto/casos/{$id}")->assertJsonCount(2, 'data.photos');
    expect(Storage::disk('r2')->allFiles())->toHaveCount(3);

    Sanctum::actingAs($c->dueno);
    $this->getJson("/v1/conjunto/casos/{$id}")->assertJsonCount(2, 'data.photos');
    $this->postJson("/v1/conjunto/casos/{$id}/responder", ['body' => 'Listo.', 'estado' => 'resuelto'])->assertOk();

    $this->travel(91)->days();
    $this->artisan('conjuntos:podar-casos')->assertSuccessful();
    // La de la aplicación sigue: ese caso no se ha resuelto.
    expect(Storage::disk('r2')->allFiles())->toHaveCount(1)->and(DB::table('complex_cases')->where('id', $id)->exists())->toBeTrue();
    $this->travel(2)->years();
    $this->artisan('conjuntos:podar-casos')->assertSuccessful();
    expect(DB::table('complex_cases')->where('id', $id)->exists())->toBeFalse();
});

it('al borrar la cuenta no queda lo que escribió, ni sus fotos, ni su placa', function () {
    $c = conModulo('pqrs');
    Sanctum::actingAs($ana = $c->vecino('1', '101'));
    $foto = UploadedFile::fake()->createWithContent('f.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    $id = $this->post('/v1/mi-conjunto/casos', UN_CASO + ['photos' => [$foto]], ['Accept' => 'application/json'])->assertCreated()->json('id');
    app(BajaDeLaCuenta::class)->anonimizar($ana);
    expect(DB::table('complex_cases')->where('id', $id)->value('description'))->toBe(BajaDeLaCuenta::MENSAJE)
        ->and(Storage::disk('r2')->allFiles())->toBe([])
        ->and(app(BajaDeLaCuenta::class)->loQueQueda((int) $ana->getKey())['casos_del_conjunto'])->toBe(0);
});
