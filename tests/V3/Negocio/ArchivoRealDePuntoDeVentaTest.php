<?php

declare(strict_types=1);

use App\Imports\LectorDeArchivoDeCatalogo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;

// Los puntos de venta exportan .xls BIFF viejo: la librería sola lo lee mal o pierde las tildes.
function archivoBiff2EnDisco(array $encabezados, array $filas): string
{
    $texto = function (int $fila, int $col, string $v): string {
        $v = mb_convert_encoding($v, 'CP1252', 'UTF-8');
        $cuerpo = pack('vv', $fila, $col)."\x00\x00\x00".chr(strlen($v)).$v;

        return pack('vv', 0x04, strlen($cuerpo)).$cuerpo;
    };

    $numero = function (int $fila, int $col, float $v): string {
        $cuerpo = pack('vv', $fila, $col)."\x00\x00\x00".pack('d', $v);

        return pack('vv', 0x03, strlen($cuerpo)).$cuerpo;
    };

    $bytes = "\x09\x00\x04\x00".pack('vv', 0, 0x10);

    foreach ($encabezados as $c => $h) {
        $bytes .= $texto(0, $c, $h);
    }

    foreach ($filas as $f => $valores) {
        foreach ($valores as $c => $v) {
            $bytes .= (is_int($v) || is_float($v))
                ? $numero($f + 1, $c, (float) $v)
                : $texto($f + 1, $c, (string) $v);
        }
    }

    $bytes .= pack('vv', 0x0A, 0);

    $ruta = sys_get_temp_dir().'/ARTICULOS-'.uniqid().'.XLS';
    file_put_contents($ruta, $bytes);

    return $ruta;
}

test('la validacion deja pasar un xls de punto de venta de verdad', function () {
    $ruta = archivoBiff2EnDisco(
        ['codigo', 'barras', 'nombre', 'existencia', 'venta1'],
        [['101608', '7707430870618', '3 CORDILLERAS 269 ML LATA', -62.0, 6000.0]],
    );

    $subido = new UploadedFile($ruta, 'ARTICULOS.XLS', null, null, true);

    expect($subido->getMimeType())->toBe('application/octet-stream');

    $v = Validator::make(
        ['archivo' => $subido],
        ['archivo' => ['required', 'file', 'extensions:xlsx,xls,csv,txt', 'max:10240']],
    );

    expect($v->passes())->toBeTrue();

    unlink($ruta);
});

test('el lector entiende el xls de punto de venta y respeta las tildes', function () {
    $ruta = archivoBiff2EnDisco(
        ['codigo', 'barras', 'nombre', 'existencia', 'venta1'],
        [
            ['101608', '7707430870618', 'AREPA PEQUEÑA', -62.0, 3000.0],
            ['100774', '7702191163498', 'PAÑAL WINNY ETAPA 3', -130.0, 2500.0],
        ],
    );

    $filas = (new LectorDeArchivoDeCatalogo)->leer($ruta);

    expect($filas)->toHaveCount(2);

    expect(array_keys($filas[0]))->toBe(['codigo', 'barras', 'nombre', 'existencia', 'venta1']);

    expect($filas[0]['nombre'])->toBe('AREPA PEQUEÑA');
    expect($filas[1]['nombre'])->toBe('PAÑAL WINNY ETAPA 3');
    expect($filas[0]['barras'])->toBe('7707430870618');
    expect((float) $filas[1]['venta1'])->toBe(2500.0);

    unlink($ruta);
});

test('el lector reconoce que un csv NO es biff2 y lo deja a la libreria', function () {
    $ruta = sys_get_temp_dir().'/catalogo-'.uniqid().'.csv';
    file_put_contents($ruta, "codigo_barras,nombre,precio\n7702011000011,ARROZ,4800\n");

    $lector = new LectorDeArchivoDeCatalogo;

    expect($lector->esBiff2($ruta))->toBeFalse();

    $filas = $lector->leer($ruta);

    expect($filas)->toHaveCount(1);
    expect($filas[0]['nombre'])->toBe('ARROZ');

    unlink($ruta);
});
