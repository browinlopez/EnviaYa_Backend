<?php

declare(strict_types=1);

namespace App\Services\Reportes;

use App\Services\Ajustes;
use App\Services\GeneradorDeReportes;
use Carbon\Carbon;
use Illuminate\Http\Request;

// Avance del mes contra las metas de Ajustes, con los números de los reportes y su ritmo.
class MetasDelMes
{
    public function __construct(private GeneradorDeReportes $reportes) {}

    public function calcular(): array
    {
        $hoy = Carbon::now('America/Bogota');
        $inicio = $hoy->copy()->startOfMonth();
        $diasMes = $hoy->daysInMonth;
        $transcurridos = $hoy->day;

        $consulta = Request::create('/', 'GET', ['from' => $inicio->toDateString(), 'to' => $hoy->toDateString()]);
        $v = $this->reportes->ventanaDelReporte($consulta);
        $f = $this->reportes->filtrosDelReporte($consulta);
        $finanzas = $this->reportes->reporteFinanciero($v, $f)['totals'];
        $operacion = $this->reportes->reporteOperacional($v, $f)['totals'];

        // Lo que se acumula se proyecta al ritmo del mes; un porcentaje se compara tal cual.
        $ritmo = fn (float $actual) => round($actual / max(1, $transcurridos) * $diasMes, 2);

        $metas = [
            ['clave' => 'pedidos', 'etiqueta' => 'Pedidos entregados', 'unidad' => 'numero',
                'meta' => (int) Ajustes::valor('metas.pedidos_mes'), 'actual' => (float) $finanzas['orders'], 'acumula' => true],
            ['clave' => 'ventas', 'etiqueta' => 'Ventas de la app', 'unidad' => 'pesos',
                'meta' => (int) Ajustes::valor('metas.ventas_mes'), 'actual' => (float) $finanzas['revenue'], 'acumula' => true],
            ['clave' => 'a_tiempo', 'etiqueta' => 'Entregas a tiempo', 'unidad' => 'porcentaje',
                'meta' => round((float) Ajustes::valor('metas.a_tiempo') * 100, 1), 'actual' => (float) ($operacion['on_time_rate'] ?? 0), 'acumula' => false],
        ];

        return [
            'mes' => $inicio->toDateString(),
            'dias_transcurridos' => $transcurridos,
            'dias_mes' => $diasMes,
            'metas' => array_values(array_map(function (array $m) use ($ritmo) {
                $proyeccion = $m['acumula'] ? $ritmo($m['actual']) : $m['actual'];
                unset($m['acumula']);

                return $m + [
                    'proyeccion' => $proyeccion,
                    'avance' => round($m['actual'] / $m['meta'] * 100, 1),
                    'llega' => $proyeccion >= $m['meta'],
                ];
            }, array_filter($metas, fn ($m) => $m['meta'] > 0))),
        ];
    }
}
