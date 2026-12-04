<?php

declare(strict_types=1);

use App\Services\AgrupadorDeVariantes;

// Agrupar de más junta productos distintos en una ficha; de menos, repite el mismo en la vitrina.
function agrupador(): AgrupadorDeVariantes
{
    return new AgrupadorDeVariantes;
}

function producto(int $id, string $nombre, ?int $categoria = 1, ?string $marca = null, ?string $imagen = null): array
{
    return [
        'products_id' => $id,
        'name' => $nombre,
        'barcode' => null,
        'brand' => $marca,
        'category_id' => $categoria,
        'image' => $imagen,
    ];
}

it('separa el nucleo de la presentacion', function (string $nombre, string $nucleo, ?string $etiqueta) {
    [$n, $e] = agrupador()->leer($nombre);

    expect($n)->toBe($nucleo);
    expect($e)->toBe($etiqueta);
})->with([
    ['SALSA DE TOMATE SAN JORGE  *170 GR', 'JORGE SALSA SAN TOMATE', '170 g'],
    ['SALSA TOMATE SAN JORGE  *1000 GR', 'JORGE SALSA SAN TOMATE', '1000 g'],

    ['MR TEA DURAZNO 500ML', 'MR TEA', 'Durazno 500 ml'],
    ['MR TEA LIMON 1.5 LT', 'MR TEA', 'Limon 1,5 L'],

    ['COCA COLA 1.5', 'COCA COLA', '1,5 L'],

    ['PANAL WINNY ETAPA 3', 'PANAL WINNY', 'Etapa 3'],
    ['PANAL WINNY ETAPA 0', 'PANAL WINNY', 'Etapa 0'],

    ['VELON BLANCO SAN JORGE # 004', 'JORGE SAN VELON', 'Blanco # 004'],

    ['DESODORANTE REXONA CLINICAL HOMBRE 8,5 GR', 'CLINICAL DESODORANTE REXONA', 'Hombre 8,5 g'],
    ['DESODORANTE REXONA CLINICAL MUJER 8,5 GR', 'CLINICAL DESODORANTE REXONA', 'Mujer 8,5 g'],
]);

it('no confunde el numero de la medida con el de la variante', function () {
    [, $etiqueta] = agrupador()->leer('GASEOSA COCA COLA ORIGINAL 2.25');

    expect($etiqueta)->toBe('Original 2,25 L');
});

it('agrupa las presentaciones de un mismo producto', function () {
    $grupos = agrupador()->agrupar([
        producto(1, 'SALSA DE TOMATE SAN JORGE  *170 GR'),
        producto(2, 'SALSA DE TOMATE SAN JORGE 400G'),
        producto(3, 'SALSA TOMATE SAN JORGE  *1000 GR'),
    ]);

    expect($grupos)->toHaveCount(1);
    expect($grupos[0]['miembros'])->toHaveCount(3);

    $etiquetas = array_column($grupos[0]['miembros'], '_etiqueta');
    expect($etiquetas)->toEqualCanonicalizing(['170 g', '400 g', '1000 g']);
});

it('NO agrupa cuando el nucleo es de una sola palabra', function () {
    $grupos = agrupador()->agrupar([
        producto(1, 'MORA'),
        producto(2, 'MORA 500 GR'),
    ]);

    expect($grupos)->toBeEmpty();
});

it('NO agrupa productos de categorias distintas', function () {
    $grupos = agrupador()->agrupar([
        producto(1, 'ACEITE RIQUISIMO 250 ML', categoria: 1),
        producto(2, 'ACEITE RIQUISIMO 500 ML', categoria: 5),
    ]);

    expect($grupos)->toBeEmpty();
});

it('NO agrupa cuando dos variantes tendrian la misma etiqueta', function () {
    $grupos = agrupador()->agrupar([
        producto(1, 'ARROZ DIANA 500 GR'),
        producto(2, 'ARROZ DIANA 500G'),
    ]);

    expect($grupos)->toBeEmpty();
});

it('NO agrupa cuando alguna variante no declara presentacion', function () {
    $grupos = agrupador()->agrupar([
        producto(1, 'SALSA DE TOMATE FRUCO'),
        producto(2, 'SALSA DE TOMATE FRUCO 80 GR'),
    ]);

    expect($grupos)->toBeEmpty();
});

it('NO agrupa un producto solo', function () {
    $grupos = agrupador()->agrupar([producto(1, 'PANELA GRANDE')]);

    expect($grupos)->toBeEmpty();
});

it('nombra el grupo sin nada que distinga a una variante de otra', function () {
    $grupos = agrupador()->agrupar([
        producto(1, 'GASEOSA COCA COLA ORIGINAL 1LT'),
        producto(2, 'GASEOSA COCA COLA ORIGINAL 250 ML'),
    ]);

    expect($grupos)->toHaveCount(1);
    expect($grupos[0]['name'])->toBe('COCA COLA');
});

it('quita la palabra de variante del nombre del grupo', function () {
    $grupos = agrupador()->agrupar([
        producto(1, 'PANAL WINNY ETAPA 0', categoria: 5),
        producto(2, 'PANAL WINNY ETAPA 3', categoria: 5),
    ]);

    expect($grupos[0]['name'])->toBe('PANAL WINNY');
});

it('quita el sabor del nombre cuando el grupo tiene varios', function () {
    $grupos = agrupador()->agrupar([
        producto(1, 'GASEOSA POSTOBON UVA 1.5 LT', categoria: 2),
        producto(2, 'GASEOSA POSTOBON MANZANA 400ML', categoria: 2),
    ]);

    expect($grupos[0]['name'])->toBe('POSTOBON');
});

it('deja la marca del grupo en null cuando sus variantes no coinciden', function () {
    $grupos = agrupador()->agrupar([
        producto(1, 'SALSA DE TOMATE SAN JORGE  *170 GR', marca: 'San Jorge'),
        producto(2, 'SALSA DE TOMATE SAN JORGE 400G', marca: 'Fruco'),
    ]);

    expect($grupos[0]['brand'])->toBeNull();
});

it('toma como imagen del grupo la primera que tenga una variante', function () {
    $grupos = agrupador()->agrupar([
        producto(1, 'SALSA DE TOMATE SAN JORGE  *170 GR', imagen: null),
        producto(2, 'SALSA DE TOMATE SAN JORGE 400G', imagen: 'https://ejemplo/foto.jpg'),
    ]);

    expect($grupos[0]['image'])->toBe('https://ejemplo/foto.jpg');
});

it('junta lo que dos catalogos escriben distinto', function () {
    $grupos = agrupador()->agrupar([
        producto(1, 'GASEOSA COCA COLA ORIGINAL 1LT', categoria: 2),
        producto(2, 'COCA COLA 3 LT', categoria: 2),
        producto(3, 'COCA COLA PET 400 ML', categoria: 2),
    ]);

    expect($grupos)->toHaveCount(1);
    expect($grupos[0]['miembros'])->toHaveCount(3);
});

it('el envase distingue pero no parte el grupo', function () {
    [, $etiqueta] = agrupador()->leer('COCA COLA PET 400 ML');

    expect($etiqueta)->toBe('Pet 400 ml');
});

it('lee bien los nombres con enie', function () {
    [$nucleo, $etiqueta] = agrupador()->leer('HIT NARANJA PIÑA 1.5');

    expect($nucleo)->toBe('HIT');
    expect($etiqueta)->toBe('Naranja Pina 1,5 L');
});

it('NO agrupa por una palabra que solo nombra una clase de producto', function () {
    $grupos = agrupador()->agrupar([
        producto(1, 'AGUA 5 LITROS', categoria: 2),
        producto(2, 'AGUA MANZANA 600ML', categoria: 2),
    ]);

    expect($grupos)->toBeEmpty();
});

it('SI agrupa por una sola palabra cuando esa palabra es la marca', function () {
    $grupos = agrupador()->agrupar([
        producto(1, 'HIT FRUTAS TROPICALES 200 ML', categoria: 2),
        producto(2, 'HIT MANGO 1.5', categoria: 2),
    ]);

    expect($grupos)->toHaveCount(1);
    expect($grupos[0]['name'])->toBe('HIT');
});
