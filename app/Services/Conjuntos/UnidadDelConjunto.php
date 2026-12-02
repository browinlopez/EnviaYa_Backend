<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Busca o crea la torre y el apartamento de una dirección dentro de su conjunto (ADR-003). */
class UnidadDelConjunto
{
    // Palabras que la gente antepone al número; las abreviaturas solo cuentan delante de una cifra.
    private const TORRE = '/^(?:(?:TORRE|BLOQUE|INTERIOR|EDIFICIO)\s*[-#.:]?\s*|(?:TOR|TO|T|BLQ|BL|INT)\s*[-#.:]?\s*(?=\d))/u';

    private const APARTAMENTO = '/^(?:(?:APARTAMENTO|APTO|APT|AP|CASA|UNIDAD)\s*[-#.:]?\s*(?=\S))/u';

    /** «T2», «Torre 2», «torre 02» y «TORRE-2» son la torre «2»; «Torre A» es la «A». */
    public static function codigoDeTorre(?string $texto): ?string
    {
        return self::codigo($texto, self::TORRE);
    }

    /** «Apto 502», «502» y «apto. 502» son el «502»; «502b» es el «502B». */
    public static function codigoDeApartamento(?string $texto): ?string
    {
        return self::codigo($texto, self::APARTAMENTO);
    }

    /** La unidad (torre + apartamento) en ese conjunto; null si falta alguno de los dos textos. */
    public function buscarOCrear(int $complexId, ?string $torre, ?string $apartamento): ?int
    {
        $codigoTorre = self::codigoDeTorre($torre);
        $codigoApto = self::codigoDeApartamento($apartamento);

        if ($codigoTorre === null || $codigoApto === null) {
            return null;
        }

        // insertOrIgnore sobre los UNIQUE: dos vecinos guardando a la vez no duplican la torre.
        DB::table('complex_towers')->insertOrIgnore([
            'complex_id' => $complexId, 'code' => $codigoTorre, 'name' => trim((string) $torre),
        ]);
        $torreId = (int) DB::table('complex_towers')
            ->where('complex_id', $complexId)->where('code', $codigoTorre)->value('id');

        DB::table('complex_units')->insertOrIgnore([
            'complex_id' => $complexId, 'tower_id' => $torreId, 'unit_code' => $codigoApto,
        ]);

        return (int) DB::table('complex_units')
            ->where('tower_id', $torreId)->where('unit_code', $codigoApto)->value('id');
    }

    private static function codigo(?string $texto, string $prefijo): ?string
    {
        $limpio = Str::upper(Str::ascii(trim((string) $texto)));
        $limpio = (string) preg_replace('/\s+/', ' ', $limpio);
        $limpio = (string) preg_replace($prefijo, '', $limpio);
        $limpio = (string) preg_replace('/[^A-Z0-9]/', '', $limpio);

        if ($limpio === '') {
            return null;
        }

        // «02» y «2» son la misma; un código con letras se deja como viene.
        return ctype_digit($limpio) ? (string) (int) $limpio : $limpio;
    }
}
