<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// `paid` decide si a una tienda ya se le pagó: equivocarla es cobrar dos veces o no cobrar.

/** @return array{0: int, 1: int, 2: int} [cobrado, rechazado, sin cobrar] */
function pedidosConCadaPagoDelPanel(): array
{
    $e = Pedidos::armar();
    $cobrado = Flota::despachado($e);
    Flota::entregar($e, $cobrado, $e->domi);
    $rechazado = Flota::aceptado($e);
    DB::table('payments')->where('sale_id', $rechazado)->update(['status' => 'failed']);
    $sinCobrar = Flota::aceptado($e);

    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema']));

    return [$cobrado, $rechazado, $sinCobrar];
}

function banderaPagadaDelPanel(object $test, int $pedido): mixed
{
    $fila = collect($test->getJson('/v1/admin/orders')->assertOk()->json('data'))
        ->firstWhere('orderSales_id', $pedido);

    expect($fila)->not->toBeNull('El pedido no salió en el listado del panel.');

    return $fila['paid'];
}

it('un pago aprobado sale como pagado, y uno rechazado no', function () {
    [$aprobado, $rechazado, $sinPago] = pedidosConCadaPagoDelPanel();

    // Las tres juntas: lo que fija la condición es que el rechazado NO cuente.
    expect((int) banderaPagadaDelPanel($this, $aprobado))->toBe(1);
    expect((int) banderaPagadaDelPanel($this, $rechazado))->toBe(0);
    expect((int) banderaPagadaDelPanel($this, $sinPago))->toBe(0);
});

it('el filtro de "sin pago" trae los que nadie pagó', function () {
    [$aprobado, $rechazado] = pedidosConCadaPagoDelPanel();

    // Subconsulta correlacionada por el alias `o`: rota, devolvería todo o nada.
    $ids = collect($this->getJson('/v1/admin/orders?state_group=sin_pago')->assertOk()->json('data'))
        ->pluck('orderSales_id')->all();

    expect($ids)->toContain($rechazado);
    expect($ids)->not->toContain($aprobado);
});

it('las dos constantes valen lo que valian en el rasgo', function () {
    // El 6 (DEVOLVIENDO) cuenta como activo: alguien lleva el pedido encima.
    expect(OrdersSales::ACTIVOS)->toBe([1, 2, 3, 6]);
    // En la V3 solo `succeeded` es plata recibida (#40, MAPEO-V2-V3: `paid` = `succeeded`).
    expect(Payment::COBRADOS)->toBe(['succeeded']);

    expect(OrdersSales::ACTIVOS)->toBe([
        OrdersSales::NUEVO, OrdersSales::PREPARANDO, OrdersSales::EN_CAMINO, OrdersSales::DEVOLVIENDO,
    ]);
    expect(OrdersSales::ACTIVOS)->not->toContain(OrdersSales::ENTREGADO);
    expect(OrdersSales::ACTIVOS)->not->toContain(OrdersSales::CANCELADO);
});

it('no queda una segunda casa para los objetos de consulta', function () {
    expect(is_dir(base_path('app/Support/Consultas')))->toBeFalse();

    // Control: con un camino mal escrito, «no existe» sería verdad sin significar nada.
    expect(is_dir(base_path('app/Queries')))->toBeTrue();
    expect(is_file(base_path('app/Queries/PedidosDelPanel.php')))->toBeTrue();
});

it('no vuelve a haber copias privadas de los pedidos activos', function () {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(base_path('app'), FilesystemIterator::SKIP_DOTS)
    );

    $rxConst = '~(private|protected)\s+const\s+ACTIVOS\s*=~';
    $rxLiteral = '~\[\s*1\s*,\s*2\s*,\s*3\s*\]~';

    $copias = [];
    $revisados = 0;

    foreach ($it as $fichero) {
        if ($fichero->getExtension() !== 'php') {
            continue;
        }

        $revisados++;

        // Sin comentarios: una cabecera que narra la forma mala no es una copia.
        $codigo = implode('', array_map(
            fn ($t) => is_array($t)
                ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1])
                : $t,
            token_get_all(file_get_contents($fichero->getPathname())),
        ));

        foreach (['constante privada' => $rxConst, 'literal [1, 2, 3]' => $rxLiteral] as $que => $rx) {
            if (preg_match($rx, $codigo)) {
                $copias[] = basename($fichero->getPathname()).' -> '.$que;
            }
        }
    }

    // Control: con la carpeta vacía, «ninguna copia» sería verdad estando ciego.
    expect($revisados)->toBeGreaterThan(300);

    expect(preg_match($rxConst, 'private const ACTIVOS = [1, 2, 3];'))->toBe(1);
    expect(preg_match($rxConst, 'public const ACTIVOS = [1, 2, 3];'))->toBe(0);
    expect(preg_match($rxLiteral, "whereIn('state', [1, 2, 3])"))->toBe(1);
    expect(preg_match($rxLiteral, "whereIn('state', OrdersSales::ACTIVOS)"))->toBe(0);

    expect($copias)->toBe([]);
});
