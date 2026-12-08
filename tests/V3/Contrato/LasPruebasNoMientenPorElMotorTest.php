<?php

declare(strict_types=1);

// Dos pruebas que pasan sin probar: SQL con comillas de un motor y flechas que escriben copias.
it('ninguna prueba compara SQL con el entrecomillado de un motor', function () {
    $raiz = base_path('tests');
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS)
    );

    // Solo líneas que comparan SQL: la prosa de los comentarios puede llevar comillas.
    $rx = '~(str_contains|str_starts_with|preg_match|===|\$exactas\()[^\n]*'
        .'(from|join|into|update|table)\s+\\\\?"[a-z_]+\\\\?"~i';

    $sospechosas = [];
    $revisados = 0;

    foreach ($it as $fichero) {
        if ($fichero->getExtension() !== 'php') {
            continue;
        }

        // Este archivo lleva las formas malas como cadenas de control: revisarse a sí mismo daría rojo.
        if ($fichero->getFilename() === basename(__FILE__)) {
            continue;
        }

        $revisados++;
        $lineas = file($fichero->getPathname(), FILE_IGNORE_NEW_LINES) ?: [];

        foreach ($lineas as $n => $linea) {
            // La prosa de los docbloques y los comentarios no se juzga.
            $limpia = ltrim($linea);

            if (str_starts_with($limpia, '*') || str_starts_with($limpia, '//')
                || str_starts_with($limpia, '/*')) {
                continue;
            }

            if (preg_match($rx, $linea)) {
                $sospechosas[] = basename($fichero->getPathname()).':'.($n + 1);
            }
        }
    }

    // Control: con la carpeta vacía, «ninguna sospechosa» sería verdad sin significar nada.
    expect($revisados)->toBeGreaterThan(100);

    // Sin estas dos, una expresión que no casa con nada pasaría igual.
    expect(preg_match($rx, 'str_contains($q->sql, \'from "business" where x\')'))->toBe(1);
    expect(preg_match($rx, 'str_contains($sql, \'from business where x\')'))->toBe(0);

    expect($sospechosas)->toBe([]);
});

it('ninguna prueba acumula dentro de una funcion flecha', function () {
    $raiz = base_path('tests');
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS)
    );

    // Una flecha que asigna escribe en una copia; dentro de una flecha solo vale devolver.
    $rx = '~\bfn\s*\([^)]*\)\s*=>\s*\$\w+\s*(\[\s*\]\s*=[^=]|\+\+|--|\.=|\+=)~';

    $malas = [];
    $revisados = 0;

    foreach ($it as $fichero) {
        if ($fichero->getExtension() !== 'php') {
            continue;
        }

        // Este archivo lleva las formas malas como cadenas de control: revisarse a sí mismo daría rojo.
        if ($fichero->getFilename() === basename(__FILE__)) {
            continue;
        }

        $revisados++;
        $lineas = file($fichero->getPathname(), FILE_IGNORE_NEW_LINES) ?: [];

        foreach ($lineas as $n => $linea) {
            $limpia = ltrim($linea);

            if (str_starts_with($limpia, '*') || str_starts_with($limpia, '//')
                || str_starts_with($limpia, '/*')) {
                continue;
            }

            if (preg_match($rx, $linea)) {
                $malas[] = basename($fichero->getPathname()).':'.($n + 1);
            }
        }
    }

    expect($revisados)->toBeGreaterThan(100);

    /* Las dos mitades del control, con el caso real que lo motivó. */
    expect(preg_match($rx, 'DB::listen(fn ($q) => $sentencias[] = $q->sql);'))->toBe(1);
    expect(preg_match($rx, 'DB::listen(function ($q) use (&$s) { $s[] = $q->sql; });'))->toBe(0);
    expect(preg_match($rx, '$mapeado = array_map(fn ($x) => $x->id, $filas);'))->toBe(0);

    expect($malas)->toBe([]);
});
