{{-- Ingresos, gastos y presupuesto de un mes. No reemplaza los estados financieros del contador. --}}
@php
    $plata = fn ($v) => ($v < 0 ? '−' : '') . '$ ' . number_format(abs((float) $v), 0, ',', '.');
    $r = $d['resumen'];
    $mes = $d['mes']->locale('es');
    $dia = fn ($f) => \Illuminate\Support\Carbon::parse($f)->format('d/m/Y');
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <x-pdf.estilos />
    <style>.kpis td.tercio { width: 33.3%; }</style>
</head>
<body>
    <h1 style="font-size: 20pt;">Ingresos y gastos</h1>
    <p class="gris">{{ $d['conjunto'] }}@if ($d['nit']) · NIT {{ $d['nit'] }}@endif · {{ ucfirst($mes->isoFormat('MMMM [de] YYYY')) }} · {{ $r['cierre'] ? 'Mes cerrado' : 'Mes sin cerrar: las cifras pueden cambiar' }}</p>
    <table class="kpis"><tr>
        <td class="tercio"><div class="kpi"><small>Ingresos</small><b>{{ $plata($r['entro']) }}</b></div></td>
        <td class="tercio"><div class="kpi"><small>Gastos</small><b>{{ $plata($r['salio']) }}</b></div></td>
        <td class="tercio"><div class="kpi"><small>Diferencia</small><b>{{ $plata($r['queda']) }}</b></div></td>
    </tr></table>
    @foreach (['Ingresos' => $r['ingresos'], 'Gastos' => $r['gastos']] as $titulo => $filas)
        <div class="junto"><h3>{{ $titulo }} por categoría</h3>
        <div class="tabla"><table>
            <thead><tr><th>Categoría</th><th class="n">Valor</th></tr></thead>
            @forelse ($filas as $f)<tr><td>{{ $f['name'] }}</td><td class="n">{{ $plata($f['total']) }}</td></tr>@empty<tr><td colspan="2">Nada anotado este mes.</td></tr>@endforelse
        </table></div></div>
    @endforeach
    @if ($d['presupuesto'])
        <h3>Presupuesto {{ $mes->year }}</h3>
        <div class="tabla"><table>
            <thead><tr><th>Categoría</th><th class="n">Presupuesto del año</th><th class="n">Gastado</th><th class="n">Queda</th></tr></thead>
            @foreach ($d['presupuesto'] as $p)<tr><td>{{ $p['name'] }}</td><td class="n">{{ $plata($p['presupuesto']) }}</td><td class="n">{{ $plata($p['gastado']) }}</td><td class="n">{{ $plata($p['presupuesto'] - $p['gastado']) }}</td></tr>@endforeach
        </table></div>
    @endif
    @if ($d['movimientos'])
        <h3 class="salto">Movimientos anotados</h3>
        <div class="tabla"><table>
            <thead><tr><th>Fecha</th><th>Categoría</th><th>Descripción</th><th class="n">Valor</th></tr></thead>
            @foreach ($d['movimientos'] as $m)<tr><td>{{ $dia($m['happened_on']) }}</td><td>{{ $m['category'] }}</td><td>{{ $m['description'] }}@if ($m['supplier'])<br><span class="gris">{{ $m['supplier'] }}</span>@endif</td><td class="n">{{ $m['kind'] === 'gasto' ? '−' : '' }}{{ $plata($m['amount']) }}</td></tr>@endforeach
        </table></div>
    @endif
    <p class="nota">Las cuotas de administración son los pagos que la administración confirmó este mes, menos los que anuló. Este informe es de control: no reemplaza los estados financieros del contador.</p>
</body>
</html>
