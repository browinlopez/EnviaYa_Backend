<?php

declare(strict_types=1);

namespace App\Imports;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use Throwable;

// Lee el Excel de cartera como lo escribe la gente: «$ 250.000», «dic 2026», «Apto».
final class FilasDeCartera
{
    public const COLUMNAS = ['torre', 'apartamento', 'concepto', 'periodo', 'saldo'];

    private const OTROS_NOMBRES = [
        'bloque' => 'torre', 'interior' => 'torre', 'apto' => 'apartamento', 'casa' => 'apartamento', 'unidad' => 'apartamento',
        'mes' => 'periodo', 'valor' => 'saldo', 'deuda' => 'saldo',
    ];

    private const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

    public function __construct(private readonly LectorDeArchivoDeCatalogo $lector) {}

    /**
     * Cada fila con su número en Excel; las vacías se saltan.
     *
     * @return array<int, array<string, mixed>>
     */
    public function leer(string $ruta): array
    {
        $filas = [];
        foreach (array_values($this->lector->leer($ruta)) as $i => $cruda) {
            $fila = [];
            foreach ($cruda as $clave => $valor) {
                $clave = (string) $clave;
                $fila[self::OTROS_NOMBRES[$clave] ?? $clave] = is_string($valor) ? trim($valor) : $valor;
            }
            $fila = array_intersect_key($fila, array_flip(self::COLUMNAS));
            if (array_filter($fila, fn ($v) => $v !== null && $v !== '') !== []) {
                // La fila 1 son los títulos.
                $filas[$i + 2] = $fila;
            }
        }

        return $filas;
    }

    /** El valor en pesos, o null si no es una cifra. */
    public static function dinero(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return round((float) $v, 2);
        }
        $t = (string) preg_replace('/[\s$\x{00A0}]|COP/iu', '', (string) $v);
        // Con puntos de mil a la colombiana, con comas a la gringa, o sin separadores.
        $limpio = match (1) {
            preg_match('/^-?\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $t) => str_replace(['.', ','], ['', '.'], $t),
            preg_match('/^-?\d{1,3}(,\d{3})+(\.\d{1,2})?$/', $t) => str_replace(',', '', $t),
            preg_match('/^-?\d+([.,]\d{1,2})?$/', $t) => str_replace(',', '.', $t),
            default => null,
        };

        return $limpio === null ? null : round((float) $limpio, 2);
    }

    /** El primer día del mes, o null si no se entiende. */
    public static function periodo(mixed $v): ?string
    {
        try {
            if (is_int($v) || is_float($v)) {
                // Una fecha de Excel es un número de días; 36526 es el año 2000.
                return $v >= 36526 && $v < 73051 ? CarbonImmutable::instance(Date::excelToDateTimeObject($v))->startOfMonth()->toDateString() : null;
            }
        } catch (Throwable) {
            return null;
        }
        $t = Str::lower(Str::ascii(trim((string) $v)));
        [$anio, $mes] = match (1) {
            preg_match('/^(20\d{2})[-\/.](\d{1,2})([-\/.]\d{1,2})?$/', $t, $m) => [$m[1], $m[2]],
            preg_match('/^(?:\d{1,2}[-\/.])?(\d{1,2})[-\/.](20\d{2})$/', $t, $m) => [$m[2], $m[1]],
            preg_match('/^([a-z]{3})[a-z]*\.?(?:\s+de|\s+del)?[\s\-\/]+(20\d{2})$/', $t, $m) => [$m[2], (int) array_search($m[1], self::MESES, true) + (in_array($m[1], self::MESES, true) ? 1 : 0)],
            default => [0, 0],
        };
        $mes = (int) $mes;

        return $mes >= 1 && $mes <= 12 ? sprintf('%04d-%02d-01', (int) $anio, $mes) : null;
    }
}
