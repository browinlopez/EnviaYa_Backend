{{-- Lo que la administración muestra en la asamblea: solo cifras. --}}
@php
    use App\Services\Reportes\InformeDelConjunto;
    use Carbon\Carbon;

    $num = fn ($v) => number_format((float) $v, 0, ',', '.');
    $pct = fn ($a, $b) => $b > 0 ? number_format($a / $b * 100, 0, ',', '.') . ' %' : '—';
    $p = $d['porteria'];
    $antes = $p['entradas_anterior'];
    $contra = $antes > 0
        ? ($p['entradas'] >= $antes ? '+' : '−') . number_format(abs($p['entradas'] - $antes) / $antes * 100, 0, ',', '.') . ' % frente al periodo anterior'
        : 'sin periodo anterior para comparar';
    // Un periodo largo se agrupa por semanas: una barra por día no se lee.
    $dias = collect($p['por_dia']);
    $semanal = $dias->count() > 45;
    $barras = $semanal ? $dias->chunk(7)->map(fn ($g) => ['etiqueta' => $g->first()['etiqueta'], 'entradas' => $g->sum('entradas')])->values() : $dias->values();
    $max = max(1, (int) $barras->max('entradas'));
    $cada = max(1, (int) ceil($barras->count() / 7));
    $hoy = Carbon::parse($d['generado'])->locale('es')->isoFormat('D [de] MMMM [de] YYYY');
    $n = 0;
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <x-pdf.estilos />
    <style>
        .barras, .barras-eje { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .barras td { border: 0; padding: 0 1pt; vertical-align: bottom; height: 70pt; }
        .barra { background: #6c5ce7; width: 100%; border-radius: 2pt 2pt 0 0; }
        .barras-eje { margin-bottom: 8pt; }
        .barras-eje td { border: 0; padding: 3pt 0 0; font-size: 6.6pt; color: #575e6b; white-space: nowrap; }
        .kpis td.tercio { width: 33.3%; }
        .separa { margin-top: 22pt; }
    </style>
</head>
<body>
    <x-pdf.portada
        etiqueta="Informe de la administración"
        :titulo="$d['conjunto']"
        :bajada="'Lo que se movió en el conjunto ' . InformeDelConjunto::periodo($d) . '. Solo cifras: no lleva nombres ni apartamentos.'"
        :fecha="$hoy"
        para="Asamblea y consejo"
        publico="Copropietarios"
        :personajes="['celador-libro', 'vecino']"
    />

    @php $n++; @endphp
    <x-pdf.capitulo :n="$n" titulo="Portería" bajada="Quién entró y qué recibió el conjunto." personaje="celador-libro" />
    <table class="kpis"><tr>
        <td><div class="kpi"><small>Entradas</small><b>{{ $num($p['entradas']) }}</b><span class="gris">{{ $contra }}</span></div></td>
        <td><div class="kpi"><small>Pedidos recibidos</small><b>{{ $num($p['pedidos']) }}</b><span class="gris">pasaron por la portería</span></div></td>
        <td><div class="kpi"><small>Visitas</small><b>{{ $num($p['clases']['Visitas']) }}</b><span class="gris">{{ $pct($p['clases']['Visitas'], $p['entradas']) }} de las entradas</span></div></td>
    </tr></table>
    @if ($p['entradas'] > 0 && $barras->count() > 1)
        <div class="junto">
            <h3>Entradas por {{ $semanal ? 'semana' : 'día' }}</h3>
            <p class="gris">El {{ $semanal ? 'periodo de más movimiento tuvo' : 'día de más movimiento tuvo' }} {{ $num($max) }}.</p>
            <table class="barras"><tr>
                @foreach ($barras as $b)<td><div class="barra" style="height: {{ $b['entradas'] ? max(2, round($b['entradas'] / $max * 66)) : 0 }}pt"></div></td>@endforeach
            </tr></table>
            <table class="barras-eje"><tr>
                @foreach ($barras as $i => $b)<td>{{ $i % $cada === 0 ? $b['etiqueta'] : '' }}</td>@endforeach
            </tr></table>
        </div>
    @endif
    <div class="junto"><h3>Quién entró</h3>
    <div class="tabla"><table>
        <thead><tr><th>Clase</th><th class="n">Entradas</th><th class="n">Parte</th></tr></thead>
        @foreach ($p['clases'] as $rotulo => $v)
            <tr><td>{{ $rotulo }}</td><td class="n">{{ $num($v) }}</td><td class="n">{{ $pct($v, $p['entradas']) }}</td></tr>
        @endforeach
        <tr class="total"><td>Total</td><td class="n">{{ $num($p['entradas']) }}</td><td class="n"></td></tr>
    </table></div></div>
    @if (count($p['por_torre']))
        <div class="junto"><h3>Pedidos por torre</h3>
        <div class="tabla"><table>
            <thead><tr><th>Torre</th><th class="n">Pedidos</th></tr></thead>
            @foreach ($p['por_torre'] as $t)<tr><td>{{ $t['torre'] }}</td><td class="n">{{ $num($t['pedidos']) }}</td></tr>@endforeach
        </table></div></div>
    @endif

    @if ($d['paquetes'] !== null || $d['zonas'] !== null || $d['mudanzas'] !== null)
        @php $n++; @endphp
        <x-pdf.capitulo :n="$n" titulo="Servicios del conjunto" bajada="Lo que la administración les presta a los vecinos." personaje="celador-pulgar" salto />
        @if ($d['paquetes'] !== null)
            <div class="junto"><h3>Paquetes recibidos en portería</h3>
            <table class="kpis"><tr>
                <td><div class="kpi"><small>Recibidos</small><b>{{ $num(array_sum($d['paquetes'])) }}</b></div></td>
                <td><div class="kpi"><small>Entregados</small><b>{{ $num($d['paquetes']['entregado']) }}</b></div></td>
                <td><div class="kpi"><small>Devueltos</small><b>{{ $num($d['paquetes']['devuelto']) }}</b></div></td>
                <td><div class="kpi"><small>Siguen en portería</small><b>{{ $num($d['paquetes']['en_porteria']) }}</b></div></td>
            </tr></table></div>
        @endif
        @if ($d['zonas'] !== null)
            <div class="junto"><h3>Reservas de zonas comunes</h3>
            <div class="tabla"><table>
                <thead><tr><th>Zona</th><th class="n">Confirmadas</th><th class="n">Canceladas</th><th class="n">No aprobadas</th></tr></thead>
                @forelse ($d['zonas'] as $z)
                    <tr><td>{{ $z['zona'] }}</td><td class="n">{{ $num($z['confirmadas']) }}</td><td class="n">{{ $num($z['canceladas']) }}</td><td class="n">{{ $num($z['rechazadas']) }}</td></tr>
                @empty
                    <tr><td colspan="4">No hubo reservas en estas fechas.</td></tr>
                @endforelse
            </table></div></div>
        @endif
        @if ($d['mudanzas'] !== null)
            <div class="junto"><h3>Mudanzas</h3>
            <table class="kpis"><tr>
                <td><div class="kpi"><small>Llegaron</small><b>{{ $num($d['mudanzas']['entradas']) }}</b></div></td>
                <td><div class="kpi"><small>Se fueron</small><b>{{ $num($d['mudanzas']['salidas']) }}</b></div></td>
            </tr></table></div>
        @endif
    @endif

    @if ($d['pqrs'] !== null)
        @php $q = $d['pqrs']; @endphp
        @php $n++; @endphp
        <x-pdf.capitulo :n="$n" titulo="Lo que escribieron los vecinos" bajada="Peticiones, quejas, reclamos y sugerencias a la administración." personaje="vecino" salto />
        <table class="kpis"><tr>
            <td><div class="kpi"><small>Recibidas</small><b>{{ $num($q['total']) }}</b><span class="gris">en estas fechas</span></div></td>
            <td><div class="kpi"><small>Resueltas</small><b>{{ $num($q['terminadas']) }}</b><span class="gris">{{ $pct($q['terminadas'], $q['total']) }}</span></div></td>
            <td><div class="kpi"><small>Primera respuesta</small><b>{{ $q['horas'] === null ? '—' : number_format($q['horas'], 1, ',', '.') . ' h' }}</b><span class="gris">en promedio</span></div></td>
        </tr></table>
        <div class="tabla"><table>
            <thead><tr><th>Tipo</th><th class="n">Recibidas</th><th class="n">Resueltas</th></tr></thead>
            @foreach ($q['tipos'] as $t)<tr><td>{{ $t['tipo'] }}</td><td class="n">{{ $num($t['recibidas']) }}</td><td class="n">{{ $num($t['terminadas']) }}</td></tr>@endforeach
        </table></div>
    @endif

    @if ($d['censo'] !== null)
        @php $c = $d['censo']; @endphp
        @if ($d['pqrs'] !== null)<div class="separa"></div>@endif
        @php $n++; @endphp
        <x-pdf.capitulo :n="$n" titulo="Censo" :bajada="'Lo que declararon los apartamentos, al ' . $hoy . '.'" :salto="$d['pqrs'] === null" />
        @foreach ([
            [['Apartamentos censados', $num($c['censados']) . ($c['apartamentos'] ? ' de ' . $num($c['apartamentos']) : '')], ['Vive el propietario', $num($c['propietarios'])], ['En arriendo', $num($c['arrendatarios'])]],
            [['Carros', $num($c['carros'])], ['Motos', $num($c['motos'])], ['Mascotas', $num($c['mascotas'])]],
        ] as $fila)
            <table class="kpis"><tr>
                @foreach ($fila as [$rotulo, $v])<td class="tercio"><div class="kpi"><small>{{ $rotulo }}</small><b>{{ $v }}</b></div></td>@endforeach
            </tr></table>
        @endforeach
    @endif
</body>
</html>
