<?php

declare(strict_types=1);

use App\Http\Resources\Negocio\NegocioDelListadoResource;
use App\Http\Resources\Negocio\NegocioFavoritoResource;
use App\Models\Business;
use Illuminate\Database\Eloquent\Collection as Eloquentes;

// La app pinta el mismo negocio en varias pantallas: se fija en qué difiere exactamente cada forma.
function unNegocioParaElListado(): Business
{
    $b = new Business;
    $b->setRawAttributes([
        'busines_id' => 3,
        'name' => 'Tienda Ana',
        'description' => 'Abarrotes y fruta',
        'phone' => '3009999999',
        'address' => 'Calle 2',
        'latitude' => '4.6097100',
        'longitude' => '-74.0817500',
        'qualification' => '4.80',
        'razonSocial_DCD' => 'Tienda Ana SAS',
        'NIT' => '900123456',
        'logo' => null,
        'state' => 1,
        'accepting_orders' => 1,
        'type' => 'tienda',
        'city' => 'Bogotá',
    ], true);

    $b->setRelation('municipality', null);
    $b->setRelation('owners', new Eloquentes);
    $b->setRelation('reviews', new Eloquentes);

    return $b;
}

/** @return array<int, string> */
function clavesDelListado(bool $conDescripcion): array
{
    return array_keys((new NegocioDelListadoResource(
        unNegocioParaElListado(),
        reparto: [
            'distance_km' => 1.2,
            'delivery_fee' => 2000,
            'delivery_time_minutes' => 18,
            'in_range' => true,
        ],
        productos: [],
        resenas: [],
        estaAfiliado: true,
        conDescripcion: $conDescripcion,
    ))->resolve());
}

/** @return array<int, string> */
function clavesDeFavoritos(): array
{
    return array_keys(unFavoritoResuelto());
}

/** La forma de favoritos, resuelta: no solo sus claves. */
function unFavoritoResuelto(): array
{
    return (new NegocioFavoritoResource(
        unNegocioParaElListado(),
        favoritoId: 7,
        reparto: [
            'distance_km' => 1.2,
            'delivery_fee' => 2000,
            'in_range' => true,
        ],
        productos: [],
        resenas: [],
    ))->resolve();
}

it('los dos listados del catalogo difieren en UNA sola clave: description', function () {
    $cercania = clavesDelListado(false);
    $calificacion = clavesDelListado(true);

    expect(array_values(array_diff($calificacion, $cercania)))->toBe(['description']);
    expect(array_values(array_diff($cercania, $calificacion)))->toBe([]);
});

it('description va entre address y qualification, no al final', function () {
    $claves = clavesDelListado(true);
    $donde = array_search('description', $claves, true);

    // una clave condicional fuera del spread movería el JSON sin cambiar el contenido.
    expect($claves[$donde - 1])->toBe('address');
    expect($claves[$donde + 1])->toBe('qualification');
});

it('favoritos le falta lo que le falta, y esta dicho cual es la consecuencia', function () {
    $catalogo = clavesDelListado(true);
    $favoritos = clavesDeFavoritos();

    // Favoritos ya manda accepting_orders; los dos campos del catálogo no tienen sentido aquí.
    expect(array_values(array_diff($catalogo, $favoritos)))->toBe([
        'delivery_time_minutes',
        'is_affiliated',
    ]);
    expect(array_values(array_diff($favoritos, $catalogo)))->toBe(['favorite_id']);
});

it('desde favoritos la app SI puede saber si la tienda esta en pausa', function () {
    // Decisión del 13-nov: la tienda en pausa se ve en pausa en la ficha y en los listados.
    foreach ([clavesDeFavoritos(), clavesDelListado(true), clavesDelListado(false)] as $claves) {
        expect($claves)->toContain('accepting_orders');
    }

    // Booleano y no la cadena «0»: en JavaScript «0» es verdadera y la tienda saldría abierta.
    expect(unFavoritoResuelto()['accepting_orders'])->toBeBool();
});

it('las tres publican el propietario por el mismo presentador', function () {
    // Se fija que las tres formas lleven owners: así la cédula no vuelve por una forma nueva.
    foreach ([clavesDelListado(false), clavesDelListado(true), clavesDeFavoritos()] as $claves) {
        expect($claves)->toContain('owners');
        expect($claves)->toContain('owner_count');
    }
});
