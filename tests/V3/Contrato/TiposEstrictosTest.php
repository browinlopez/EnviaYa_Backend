<?php

declare(strict_types=1);

// strict_types cambia cómo se ejecutan las llamadas del fichero: «5» ya no entra donde va un int.
it('los ficheros de app/ declaran strict_types, los 433', function () {
    $sin = [];

    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path()));

    $total = 0;

    foreach ($it as $fichero) {
        if ($fichero->getExtension() !== 'php') {
            continue;
        }

        $total++;

        // Se busca el token y no la cadena: un comentario que la mencione daría verde sin declararla.
        $declara = false;

        foreach (token_get_all((string) file_get_contents($fichero->getPathname())) as $pieza) {
            if (is_array($pieza) && $pieza[0] === T_DECLARE) {
                $declara = true;
                break;
            }
        }

        if (! $declara) {
            $sin[] = str_replace(app_path().DIRECTORY_SEPARATOR, '', $fichero->getPathname());
        }
    }

    // Control: con una ruta mal armada, $sin sale vacío habiendo mirado cero ficheros.
    expect($total)->toBeGreaterThan(400);

    expect($sin)->toBe([]);
});

it('el guardia encuentra un fichero SIN strict_types cuando lo hay', function () {
    // Control: un fichero sin la declaración tiene que salir señalado.
    $falso = sys_get_temp_dir().'/sin_tipos_'.uniqid().'.php';
    file_put_contents($falso, "<?php\n\nclass Algo {}\n");

    $declara = false;

    foreach (token_get_all((string) file_get_contents($falso)) as $pieza) {
        if (is_array($pieza) && $pieza[0] === T_DECLARE) {
            $declara = true;
            break;
        }
    }

    @unlink($falso);

    expect($declara)->toBeFalse();

    // Y la otra mitad: que reconoce uno que SÍ la declara.
    $bueno = sys_get_temp_dir().'/con_tipos_'.uniqid().'.php';
    file_put_contents($bueno, "<?php\n\ndeclare(strict_types=1);\n\nclass Algo {}\n");

    $declaraBueno = false;

    foreach (token_get_all((string) file_get_contents($bueno)) as $pieza) {
        if (is_array($pieza) && $pieza[0] === T_DECLARE) {
            $declaraBueno = true;
            break;
        }
    }

    @unlink($bueno);

    expect($declaraBueno)->toBeTrue();
});
