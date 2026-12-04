<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use App\Services\CancelacionDelPedido;

// Los números de estado son contrato con las apps: viven en OrdersSales y en ningún otro sitio.
it('los cinco estados valen lo que valian', function () {
    expect(OrdersSales::NUEVO)->toBe(1);
    expect(OrdersSales::PREPARANDO)->toBe(2);
    expect(OrdersSales::EN_CAMINO)->toBe(3);
    expect(OrdersSales::ENTREGADO)->toBe(4);
    expect(OrdersSales::CANCELADO)->toBe(5);
    expect(OrdersSales::DEVOLVIENDO)->toBe(6);
});

it('la lista los tiene los cinco, en orden y sin repetir', function () {
    expect(OrdersSales::ESTADOS)->toBe([1, 2, 3, 4, 5, 6]);

    // Control: la lista sale de las constantes, no de un literal que pueda quedarse viejo.
    expect(OrdersSales::ESTADOS)->toContain(OrdersSales::ENTREGADO);
    expect(count(array_unique(OrdersSales::ESTADOS)))->toBe(6);
});

it('no queda ninguna copia privada de un estado en el codigo', function () {
    // Una constante privada repetida en seis clases es la misma decisión seis veces: no vuelve.
    $raiz = base_path('app');
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS)
    );

    $rx = '~(private|protected)\s+const\s+(NUEVO|PREPARANDO|EN_CAMINO|ENTREGADO|CANCELADO)\s*=~';

    $copias = [];
    $revisados = 0;

    foreach ($it as $fichero) {
        if ($fichero->getExtension() !== 'php') {
            continue;
        }

        $revisados++;

        if (preg_match_all($rx, file_get_contents($fichero->getPathname()), $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $copias[] = basename($fichero->getPathname()).' -> '.$x[1].' const '.$x[2];
            }
        }
    }

    // Control: con la carpeta vacía, «ninguna copia» sería verdad sin significar nada.
    expect($revisados)->toBeGreaterThan(300);

    /* Y que el patrón reconozca la forma mala, que es la otra mitad. */
    expect(preg_match($rx, 'private const ENTREGADO = 4;'))->toBe(1);
    expect(preg_match($rx, 'public const ENTREGADO = 4;'))->toBe(0);

    expect($copias)->toBe([]);
});

it('la constante del servicio de cancelacion apunta al modelo, no repite el 5', function () {
    // El nombre se conserva por CancelacionDelPedidoController; el número sale de OrdersSales.
    expect(CancelacionDelPedido::CANCELADO)->toBe(OrdersSales::CANCELADO);
});
