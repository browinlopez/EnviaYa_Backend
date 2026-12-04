<?php

declare(strict_types=1);

use App\Services\MediaService;

// MediaService tiene la lista de entidades en tres sitios: si divergen, una entidad se pierde.
it('RAICES y MODULOS cubren exactamente las mismas entidades', function () {
    $raices = array_keys(MediaService::RAICES);
    $modulos = array_keys(MediaService::MODULOS);

    sort($raices);
    sort($modulos);

    expect($modulos)->toBe($raices);

    // Control: dos listas vacías son iguales y la prueba pasaría sin comprobar nada.
    expect(count($raices))->toBeGreaterThan(3);
});

it('el match de nombreDe tiene una rama por cada entidad de RAICES', function () {
    // Se leen las ramas del código: una lista escrita aquí sería una cuarta copia del problema.
    $fuente = file_get_contents(base_path('app/Services/MediaService.php'));

    $desde = strpos($fuente, 'public function nombreDe');
    $hasta = strpos($fuente, 'public function carpeta');

    expect($desde)->toBeInt();
    expect($hasta)->toBeGreaterThan($desde);

    $cuerpo = substr($fuente, $desde, $hasta - $desde);

    preg_match_all("~^\s*'([a-z]+)' =>~m", $cuerpo, $m);

    $ramas = $m[1];
    $raices = array_keys(MediaService::RAICES);

    sort($ramas);
    sort($raices);

    // Control: si el patrón dejara de ver las ramas, contaría cero y la comparación fallaría.
    expect(count($ramas))->toBeGreaterThan(3);

    expect($ramas)->toBe($raices);
});

it('una entidad inventada da un error con mensaje, no un 500 de match', function () {
    // La puerta la guarda raizValida() y no el match: invertirlas cambiaría el error del cliente.
    $media = app(MediaService::class);

    expect(fn () => $media->nombreDe('inventada', 1))
        ->toThrow(RuntimeException::class, 'Tipo de entidad no admitido');

    // Control: con una entidad de la lista no lanza; si no, lo de arriba pasaría siempre.
    expect(fn () => $media->nombreDe('negocios', 999999))->not->toThrow(Throwable::class);
});

it('las listas de subconjuntos no nombran entidades que no existen', function () {
    $raices = array_keys(MediaService::RAICES);

    // Subconjuntos a propósito, pero de entidades reales: una errata deja la regla sin aplicar.
    foreach (['UNA_SOLA_IMAGEN' => MediaService::UNA_SOLA_IMAGEN,
        'SOLO_DOCUMENTOS' => MediaService::SOLO_DOCUMENTOS] as $cual => $lista) {
        expect($lista)->not->toBe([]);

        foreach ($lista as $entidad) {
            expect($raices)->toContain($entidad);
        }
    }
});
