<?php

declare(strict_types=1);

use App\Http\Resources\Domiciliario\MiFichaDeDomiciliarioResource;
use App\Models\Domiciliary;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// El id llegaba en el cuerpo y cualquier sesión leía la cédula y el contacto del domiciliario.

/** @return array{0: Domiciliary, 1: User, 2: string} */
function unDomiciliarioYSuUsuario(string $cedula = '1020304050'): array
{
    $u = Personas::con(3);
    $huella = hash('sha256', 'TOKEN-QUE-NO-DEBE-SALIR-'.$u->getKey());
    DB::table('users')->where('id', $u->getKey())->update(['email_verification_token_hash' => $huella]);

    $d = Domiciliary::where('user_id', $u->getKey())->firstOrFail();
    $d->update(['document' => $cedula, 'qualification' => 4.6]);

    return [$d->fresh(), $u->fresh(), $huella];
}

/** @return array{0: User, 1: int} */
function unTenderoConTiendaParaLaFicha(string $nombre): array
{
    [$dueno, $negocio] = Tiendas::conDueno(['name' => $nombre]);

    return [$dueno, (int) $negocio->getKey()];
}

it('un comprador con sesion ya NO puede leer la ficha de un domiciliario', function () {
    [$d, , $huella] = unDomiciliarioYSuUsuario('1020304050');

    Sanctum::actingAs(Personas::con(1));

    $r = $this->postJson('/v1/domiciliaries/showDomiciliary', [
        'domiciliary_id' => $d->domiciliary_id,
    ]);

    expect($r->status())->toBe(403);

    // Contra el contenido y no contra una clave: lo que delata la fuga es que el número esté.
    expect($r->getContent())->not->toContain('1020304050');
    expect($r->getContent())->not->toContain($huella);
});

it('el domiciliario SI lee la suya, y sin mandar el identificador', function () {
    [$d, $u] = unDomiciliarioYSuUsuario();

    Sanctum::actingAs($u);

    // Sin cuerpo: el servidor resuelve de la sesión y el cliente no manda un número ajeno.
    $r = $this->postJson('/v1/domiciliaries/showDomiciliary', []);

    expect($r->status())->toBe(200);
    expect($r->json('domiciliary_id'))->toBe($d->domiciliary_id);
});

it('el domiciliario sigue pudiendo mandar SU identificador, como la app vieja', function () {
    [$d, $u] = unDomiciliarioYSuUsuario();

    Sanctum::actingAs($u);

    $r = $this->postJson('/v1/domiciliaries/showDomiciliary', [
        'domiciliary_id' => $d->domiciliary_id,
    ]);

    expect($r->status())->toBe(200);
    expect($r->json('document'))->toBe('1020304050');
});

it('el dueno de la tienda a la que reparte SI la lee', function () {
    [$d] = unDomiciliarioYSuUsuario();

    [$dueno, $negocio] = unTenderoConTiendaParaLaFicha('Tienda Ana');

    DB::table('business_couriers')->insert([
        'business_id' => $negocio, 'courier_id' => $d->domiciliary_id, 'status' => 1,
    ]);

    Sanctum::actingAs($dueno);

    $r = $this->postJson('/v1/domiciliaries/showDomiciliary', [
        'domiciliary_id' => $d->domiciliary_id,
    ]);

    // La tienda le guarda los papeles: ve la cédula, con la misma regla que para editarlo.
    expect($r->status())->toBe(200);
    expect($r->json('document'))->toBe('1020304050');
});

it('un dueno de OTRA tienda no la lee', function () {
    [$d] = unDomiciliarioYSuUsuario();

    // Tiene tienda pero el domiciliario no reparte para ella: separa «es tendero» de «es suyo».
    [$ajeno] = unTenderoConTiendaParaLaFicha('Tienda Beto');

    Sanctum::actingAs($ajeno);

    expect($this->postJson('/v1/domiciliaries/showDomiciliary', [
        'domiciliary_id' => $d->domiciliary_id,
    ])->status())->toBe(403);
});

it('CONTROL: la sesion del comprador si llega a lo que es suyo', function () {
    // Sin esto, los 403 de arriba podrían ser una sesión mal montada.
    Sanctum::actingAs(Personas::con(1));

    expect($this->getJson('/v1/profile')->status())->toBe(200);
});

it('la forma de la respuesta NO cambio: las mismas claves que el modelo pelado', function () {
    [$d] = unDomiciliarioYSuUsuario();

    $cargado = Domiciliary::with('user', 'reviews')->find($d->domiciliary_id);

    $pelado = $cargado->toArray();
    $porResource = (new MiFichaDeDomiciliarioResource($cargado))->resolve();

    // `papeles_faltantes` se añadió a propósito; el orden lo pone la V3 al poner los alias al final.
    $esperadas = array_merge(array_keys($pelado), ['papeles_faltantes']);

    expect(array_keys($porResource))->toEqualCanonicalizing($esperadas);
    // `rol` y `access_level` ya no son columnas y el modelo oculta `must_change_password`.
    expect(array_keys($porResource['user']))
        ->toEqualCanonicalizing([...array_keys($pelado['user']), 'rol', 'access_level', 'must_change_password']);
    expect($porResource['document'])->toBe($pelado['document']);
    expect($porResource['user']['email'])->toBe($pelado['user']['email']);
});

it('una columna nueva ya NO se publica sola', function () {
    // El crudo sí la saca: es el control sin el cual «no sale» sería verdad sin salir nada.
    $d = new Domiciliary;
    $d->setRawAttributes([
        'id' => 5,
        'user_id' => 11,
        'is_available' => true,
        'document' => '1020304050',
        'qualification' => '4.60',
        'status' => 1,
        'columna_recien_migrada' => 'no deberia salir',
    ], true);

    $publicado = (new MiFichaDeDomiciliarioResource($d))->resolve();

    expect($publicado)->not->toHaveKey('columna_recien_migrada');
    expect($d->toArray())->toHaveKey('columna_recien_migrada');
});
