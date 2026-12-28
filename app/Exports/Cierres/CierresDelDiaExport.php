<?php

declare(strict_types=1);

namespace App\Exports\Cierres;

use App\Exports\Inversionista\Hojas\HojaDelInforme;
use Carbon\Carbon;
use Carbon\CarbonInterface;

// Los cierres guardados de una tienda, un día por fila: lo que el dueño revisa para cuadrar.
class CierresDelDiaExport extends HojaDelInforme
{
    private const ESTADOS = ['cuadro' => 'Cuadró', 'falto' => 'Faltó', 'sobro' => 'Sobró', 'sin_cerrar' => 'Sin cerrar',
        'sin_contar' => 'Sin contar · generado después'];

    /** @param  list<array<string, mixed>>  $dias */
    public function __construct(
        private readonly string $tienda,
        private readonly array $dias,
        private readonly CarbonInterface $desde,
        private readonly CarbonInterface $hasta,
    ) {
        parent::__construct(['generado' => now('America/Bogota')->toIso8601String()]);
    }

    public function title(): string
    {
        return 'Cierres';
    }

    protected function documento(): string
    {
        return 'Cierres del día';
    }

    protected function encabezado(): string
    {
        return 'Cierres de '.$this->tienda;
    }

    protected function pie(): string
    {
        return 'Cada cierre es la foto del día al cerrar; vale el último';
    }

    protected function alcance(): string
    {
        $fecha = fn (CarbonInterface $f) => $f->locale('es')->isoFormat('D MMM YYYY');
        $cerrados = count(array_filter($this->dias, fn ($d) => $d['estado'] !== 'sin_cerrar'));

        return 'Del '.$fecha($this->desde).' al '.$fecha($this->hasta).' · '.$cerrados.' '.($cerrados === 1 ? 'día cerrado' : 'días cerrados');
    }

    protected function columnas(): array
    {
        return ['A' => 13, 'B' => 12, 'C' => 22, 'D' => 18, 'E' => 14, 'F' => 14, 'G' => 13, 'H' => 14, 'I' => 9, 'J' => 40];
    }

    protected function cuerpo(): void
    {
        $this->tabla(
            ['Fecha', 'Estado', 'Cerró', 'Hora', 'Ventas', 'Debía haber', 'Contó', 'Diferencia', 'Cierres', 'Nota'],
            array_map(fn (array $d) => [
                $d['fecha'],
                self::ESTADOS[$d['estado']] ?? $d['estado'],
                $d['quien'] ?? null,
                isset($d['at']) ? Carbon::parse($d['at'])->setTimezone('America/Bogota')->locale('es')->isoFormat('DD/MM/YYYY h:mm a') : null,
                $d['ventas'] ?? null,
                $d['esperado'] ?? null,
                $d['contado'] ?? null,
                $d['diferencia'] ?? null,
                $d['veces'] ?? null,
                $d['nota'] ?? null,
            ], $this->dias),
            [4 => self::PESOS, 5 => self::PESOS, 6 => self::PESOS, 7 => self::PESOS, 8 => self::ENTERO],
        );
    }
}
