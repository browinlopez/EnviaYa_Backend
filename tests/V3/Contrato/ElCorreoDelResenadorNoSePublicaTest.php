<?php

declare(strict_types=1);

use App\Http\Resources\Resena\DomiciliarioDeLaResenaResource;
use App\Http\Resources\Resena\NegocioDeLaResenaResource;
use App\Http\Resources\Resena\ResenadorResource;
use App\Models\Business;
use App\Models\Buyer\Buyer;
use App\Models\Domiciliary;
use App\Models\User;

function unCompradorQueResena(): Buyer
{
    $u = new User;
    $u->setRawAttributes([
        'user_id' => 9,
        'name' => 'Ana',
        'email' => 'ana@example.com',
        'phone' => '3001234567',
        'address' => 'Calle 1',
        'qualification' => '3.00',
        'state' => 1,
    ], true);

    $b = new Buyer;
    $b->setRawAttributes([
        'buyer_id' => 4,
        'user_id' => 9,
        'qualification' => '4.50',
        'state' => 1,
    ], true);
    $b->setRelation('user', $u);

    return $b;
}

it('el bloque del resenador NO lleva el correo, ni el telefono, ni la direccion', function () {
    $publicado = (new ResenadorResource(unCompradorQueResena()))->resolve();

    foreach (['email', 'phone', 'address'] as $personal) {
        expect($publicado)->not->toHaveKey($personal);
    }

    // La lista de reseñas es pública: el correo no puede estar ni como clave ni como valor.
    expect(json_encode($publicado))->not->toContain('ana@example.com');
});

it('CONTROL: el bloque SI lleva lo suyo, o no estaria comprobando nada', function () {
    $publicado = (new ResenadorResource(unCompradorQueResena()))->resolve();

    // Control: un Resource vacío también pasaría la de arriba.
    expect(array_keys($publicado))->toBe(['user_id', 'name', 'qualification', 'state']);
    expect($publicado['name'])->toBe('Ana');
});

it('qualification y state salen de buyer, no de user', function () {
    // Valores distintos a propósito: leer el bloque equivocado cambiaría el dato sin cambiar la clave.
    $publicado = (new ResenadorResource(unCompradorQueResena()))->resolve();

    expect($publicado['qualification'])->toBe('4.50');
});

it('el negocio de la resena no es el de la ficha: la diferencia es city', function () {
    $b = new Business;
    $b->setRawAttributes([
        'busines_id' => 2,
        'name' => 'Tienda Ana',
        'phone' => '3009999999',
        'address' => 'Calle 2',
        'qualification' => '4.80',
        'razonSocial_DCD' => 'Tienda Ana SAS',
        'NIT' => '900123456',
        'logo' => 'logo.png',
        'city' => 'Bogotá',
        'state' => 1,
        'type' => 'tienda',
        'accepting_orders' => 1,
    ], true);

    $publicado = (new NegocioDeLaResenaResource($b))->resolve();

    // Diez claves exactas, para que nadie una esta forma con la ficha por parecerse.
    expect(array_keys($publicado))->toBe([
        'business_id', 'name', 'phone', 'address', 'qualification',
        'razon_social', 'NIT', 'logo', 'city', 'state',
    ]);
    // business.city no existe como columna: la clave se conserva y sale null, como siempre salió.
    expect($publicado['city'])->toBeNull();
});

it('el user del domiciliario lee de user, que es la trampa de los nombres iguales', function () {
    $u = new User;
    $u->setRawAttributes([
        'user_id' => 11,
        'name' => 'Beto',
        'qualification' => '5.00',
        'state' => 1,
    ], true);

    $d = new Domiciliary;
    $d->setRawAttributes([
        'domiciliary_id' => 5,
        'user_id' => 11,
        'available' => 1,
        'qualification' => '2.00',
        'state' => 1,
    ], true);
    $d->setRelation('user', $u);

    $publicado = (new DomiciliarioDeLaResenaResource($d))->resolve();

    // Dos qualification en niveles distintos: el parecido que invita a juntar las clases.
    expect($publicado['qualification'])->toBe('2.00');
    expect($publicado['user']['qualification'])->toBe('5.00');
    expect(array_keys($publicado['user']))->toBe(['user_id', 'name', 'qualification', 'state']);
});
