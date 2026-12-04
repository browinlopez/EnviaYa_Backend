<?php

declare(strict_types=1);

namespace Tests\V3\Negocio;

use App\Models\Product\CatalogUpload;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;

// El .xls BIFF2 que exportan los puntos de venta de las tiendas, y su subida por la ruta del panel.
final class PuntoDeVenta
{
    /** @param list<string> $encabezados @param list<list<string|int|float>> $filas */
    public static function archivo(array $encabezados, array $filas): UploadedFile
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
                $bytes .= is_float($v) || is_int($v) ? $numero($f + 1, $c, (float) $v) : $texto($f + 1, $c, (string) $v);
            }
        }

        $ruta = sys_get_temp_dir().'/ARTICULOS-'.uniqid().'.XLS';
        file_put_contents($ruta, $bytes.pack('vv', 0x0A, 0));

        return new UploadedFile($ruta, 'ARTICULOS.XLS', null, null, true);
    }

    public static function subir(User $dueno, UploadedFile $archivo, ?int $categoria = null): CatalogUpload
    {
        Sanctum::actingAs($dueno);
        $id = test()->post('/v1/negocio/productos/cargas', array_filter([
            'archivo' => $archivo, 'categoria_id' => $categoria,
        ]), ['Accept' => 'application/json'])->assertStatus(202)->json('data.catalog_upload_id');

        return CatalogUpload::findOrFail($id);
    }
}
