{{-- Informe de los reportes del panel: portada, contenido y un capítulo por sección, con el diseño de los informes de VeciPa'Ya. --}}
@php
    use App\Services\Reportes\InformeDelPanel;
    use App\Services\Reportes\LecturaDelReporte;
    use Carbon\Carbon;

    $pesos = fn ($v) => $v === null ? '—' : '$ ' . number_format((float) $v, 0, ',', '.');
    $num = fn ($v, $dec = 0) => $v === null ? '—' : number_format((float) $v, $dec, ',', '.');
    $pct = fn ($v) => $v === null ? '—' : number_format((float) $v, 1, ',', '.') . ' %';
    $var = function ($a, $b) {
        $v = LecturaDelReporte::variacion($a, $b);
        if ($v === null) return 'sin base anterior';
        return ($v > 0 ? '+' : ($v < 0 ? '−' : '')) . number_format(abs($v), 1, ',', '.') . ' % vs. antes';
    };
    $tono = function ($a, $b, $subirEsBueno = true) {
        $v = LecturaDelReporte::variacion($a, $b);
        if ($v === null || abs($v) < 1) return 'gris';
        return ($v > 0) === $subirEsBueno ? 'sube' : 'baja';
    };
    $fecha = fn ($f) => Carbon::parse($f)->locale('es')->isoFormat('D MMM YYYY');
    $p = $d['periodo'];
    $s = $d['secciones'];
    $generado = Carbon::parse($d['generado'])->locale('es')->isoFormat('D [de] MMMM [de] YYYY, h:mm a');
    $iconoTono = ['bien' => '▲', 'mal' => '▼', 'ojo' => '!', 'info' => '•'];
    $paginas ??= [];
    $personajes = ['financial' => 'dinero-giro-pagado', 'commercial' => 'dueno-mostrador', 'operational' => 'domi-moto', 'businesses' => 'dueno-lupa', 'complexes' => 'celador-libro'];
    $bajadas = ['financial' => 'Cuánto entró, de dónde salió y por qué canal.', 'commercial' => 'Qué se vende y en qué categorías.', 'operational' => 'Cómo y a qué tiempo se entregó.', 'businesses' => 'Cómo le fue a cada negocio.', 'complexes' => 'Lo que se movió en cada conjunto.'];
    $diaDeHoy = Carbon::parse($d['generado'])->locale('es')->isoFormat('D [de] MMMM [de] YYYY');
    $n = 0;
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <x-pdf.estilos />
    <style>
        .barras { width: 100%; border-collapse: collapse; margin-top: 4pt; }
        .barras td { border: 0; padding: 0 1pt; vertical-align: bottom; text-align: center; height: 70pt; }
        .barra { background: #6c5ce7; width: 100%; border-radius: 2pt 2pt 0 0; }
        .barras-eje { width: 100%; border-collapse: collapse; margin-bottom: 8pt; }
        .frases td { padding: 1.5pt 0; vertical-align: top; }
        .frases td.marca { width: 12pt; font-weight: bold; }
        .t-bien { color: #0f7234; } .t-mal { color: #b42318; } .t-ojo { color: #92400e; } .t-info { color: #3a4454; }
        .barras-eje td { border: 0; padding: 2pt 0 0; font-size: 6.4pt; color: #6b6f7e; text-align: center; }
    </style>
</head>
<body>
    <x-pdf.portada
        etiqueta="Reportes · Uso interno"
        :titulo="$d['titulo']"
        :bajada="InformeDelPanel::alcance($d) . '. Cada cifra se compara con el ' . $fecha($p['desde_anterior']) . ' – ' . $fecha($p['hasta_anterior']) . '.'"
        :fecha="$diaDeHoy"
        :personajes="['el-tablero', $personajes[array_key_first($s)] ?? 'equipo-todo-al-dia']"
    />
    <x-pdf.contenido :capitulos="array_map(fn ($c) => InformeDelPanel::SECCIONES[$c], array_keys($s))" :paginas="$paginas" />

    @foreach ($s as $clave => $r)
        @php $n++; $t = $r['totals'] ?? []; $antes = $r['previous'] ?? []; @endphp
        <x-pdf.capitulo :n="$n" :titulo="InformeDelPanel::SECCIONES[$clave]" :personaje="$personajes[$clave] ?? null" :bajada="$bajadas[$clave] ?? null" :salto="$n > 1" />

        @if (count($r['lectura']))
            <x-pdf.aviso tono="saber" titulo="Lo que dicen las cifras">
                <table class="frases">
                    @foreach ($r['lectura'] as $frase)
                        <tr><td class="marca t-{{ $frase['tono'] }}">{{ $iconoTono[$frase['tono']] ?? '•' }}</td><td>{{ $frase['texto'] }}</td></tr>
                    @endforeach
                </table>
            </x-pdf.aviso>
        @endif

        @if ($clave === 'financial')
            <table class="kpis"><tr>
                @foreach ([
                    ['Ingresos de la app', $pesos($t['revenue']), $t['revenue'], $antes['revenue'] ?? null, true],
                    ['Pedidos entregados', $num($t['orders']), $t['orders'], $antes['orders'] ?? null, true],
                    ['Ticket promedio', $pesos($t['avg_ticket']), $t['avg_ticket'], $antes['avg_ticket'] ?? null, true],
                    ['Ventas de mostrador', $pesos($r['pos']['revenue'] ?? 0), $r['pos']['revenue'] ?? 0, $r['pos']['revenue_prev'] ?? null, true],
                ] as [$rot, $valor, $a, $b, $bueno])
                    <td><div class="kpi"><small>{{ $rot }}</small><b>{{ $valor }}</b><span class="{{ $tono($a, $b, $bueno) }}">{{ $var($a, $b) }}</span></div></td>
                @endforeach
            </tr></table>
            @php $serie = $r['series'] ?? []; $max = max(1, ...array_map(fn ($x) => (float) $x['revenue'], $serie ?: [['revenue' => 0]])); @endphp
            @if (count($serie))
                <h3>Ingresos por día</h3>
                <table class="barras"><tr>
                    @foreach ($serie as $dia)
                        <td><div class="barra" style="height: {{ max(1, round((float) $dia['revenue'] / $max * 66)) }}px"></div></td>
                    @endforeach
                </tr></table>
                <table class="barras-eje"><tr>
                    @foreach ($serie as $i => $dia)
                        <td>{{ $i % max(1, intdiv(count($serie), 6)) === 0 ? Carbon::parse($dia['date'])->locale('es')->isoFormat('D MMM') : '' }}</td>
                    @endforeach
                </tr></table>
            @endif
            <div class="junto"><h3>De dónde sale la plata</h3>
            <div class="tabla"><table>
                <thead><tr><th>Concepto</th><th>Este periodo</th><th>Periodo anterior</th><th>Variación</th></tr></thead>
                @foreach ([
                    ['Ventas de productos (subtotal)', 'subtotal'], ['Domicilios cobrados', 'delivery_fees'],
                    ['Descuentos', 'discounts'], ['Neto para los negocios', 'business_net'],
                ] as [$rot, $k])
                    <tr><td>{{ $rot }}</td><td>{{ $pesos($t[$k] ?? 0) }}</td><td>{{ $pesos($antes[$k] ?? 0) }}</td><td class="{{ $tono($t[$k] ?? 0, $antes[$k] ?? 0, $k !== 'discounts') }}">{{ $var($t[$k] ?? 0, $antes[$k] ?? 0) }}</td></tr>
                @endforeach
            </table></div></div>
            <div class="junto"><h3>Por canal</h3>
            <div class="tabla"><table>
                <thead><tr><th>Canal</th><th>Pedidos</th><th>Ventas</th></tr></thead>
                @foreach ($r['channels'] ?? [] as $c)
                    <tr><td>{{ $c['label'] }}</td><td>{{ $num($c['orders']) }}</td><td>{{ $pesos($c['revenue']) }}</td></tr>
                @endforeach
            </table></div></div>
        @elseif ($clave === 'commercial')
            <table class="kpis"><tr>
                @foreach ([
                    ['Unidades vendidas', $num($t['units']), $t['units'], $antes['units'] ?? null],
                    ['Pedidos', $num($t['orders']), $t['orders'], $antes['orders'] ?? null],
                    ['Unidades por pedido', $num($t['units_per_order'], 1), $t['units_per_order'], $antes['units_per_order'] ?? null],
                    ['Referencias vendidas', $num($t['distinct_products']) . ' de ' . $num($t['catalog_size']), $t['distinct_products'], $antes['distinct_products'] ?? null],
                ] as [$rot, $valor, $a, $b])
                    <td><div class="kpi"><small>{{ $rot }}</small><b>{{ $valor }}</b><span class="{{ $tono($a, $b) }}">{{ $var($a, $b) }}</span></div></td>
                @endforeach
            </tr></table>
            <div class="junto"><h3>Productos más vendidos</h3>
            <div class="tabla"><table>
                <thead><tr><th>Producto</th><th>Unidades</th><th>Ventas</th></tr></thead>
                @forelse ($r['top_products'] ?? [] as $x)
                    <tr><td>{{ $x['name'] }}</td><td>{{ $num($x['sold']) }}</td><td>{{ $pesos($x['revenue']) }}</td></tr>
                @empty
                    <tr><td colspan="3">Sin ventas en el periodo</td></tr>
                @endforelse
            </table></div></div>
            @php $totalCat = array_sum(array_map(fn ($c) => (float) $c['revenue'], $r['by_category'] ?? [])); @endphp
            <div class="junto"><h3>Por categoría</h3>
            <div class="tabla"><table>
                <thead><tr><th>Categoría</th><th>Unidades</th><th>Ventas</th><th>% de las ventas</th></tr></thead>
                @forelse ($r['by_category'] ?? [] as $c)
                    <tr><td>{{ $c['name'] }}</td><td>{{ $num($c['units']) }}</td><td>{{ $pesos($c['revenue']) }}</td><td>{{ $totalCat > 0 ? $pct((float) $c['revenue'] / $totalCat * 100) : '—' }}</td></tr>
                @empty
                    <tr><td colspan="4">Sin ventas en el periodo</td></tr>
                @endforelse
            </table></div></div>
        @elseif ($clave === 'operational')
            <table class="kpis"><tr>
                @foreach ([
                    ['Entregados', $num($t['delivered']) . ' de ' . $num($t['total_orders']), $t['delivered'], $antes['delivered'] ?? null, true],
                    ['A tiempo', $pct($t['on_time_rate']), $t['on_time_rate'], $antes['on_time_rate'] ?? null, true],
                    ['Minutos promedio', $num($t['avg_minutes'], 1), $t['avg_minutes'], $antes['avg_minutes'] ?? null, false],
                    ['Pedidos por domiciliario', $num($t['orders_per_courier'], 1), $t['orders_per_courier'], $antes['orders_per_courier'] ?? null, true],
                ] as [$rot, $valor, $a, $b, $bueno])
                    <td><div class="kpi"><small>{{ $rot }}</small><b>{{ $valor }}</b><span class="{{ $tono($a, $b, $bueno) }}">{{ $var($a, $b) }}</span></div></td>
                @endforeach
            </tr></table>
            <h3>Domiciliarios</h3>
            <div class="tabla"><table>
                <thead><tr><th>Domiciliario</th><th>Entregas</th><th>Min. promedio</th><th>A tiempo</th><th>Tarde</th></tr></thead>
                @forelse ($r['couriers'] ?? [] as $c)
                    <tr><td>{{ $c['name'] }}</td><td>{{ $num($c['delivered']) }}</td><td>{{ $num($c['avg_minutes'], 1) }}</td><td>{{ $pct($c['on_time_rate']) }}</td><td>{{ $num($c['late']) }}</td></tr>
                @empty
                    <tr><td colspan="5">Sin entregas en el periodo</td></tr>
                @endforelse
            </table></div>
        @elseif ($clave === 'businesses')
            <table class="kpis"><tr>
                @foreach ([
                    ['Negocios con pedidos', $num($t['active']) . ' de ' . $num($t['businesses']), null, null],
                    ['Ventas', $pesos($t['revenue']), $t['revenue'], $antes['revenue'] ?? null],
                    ['Pedidos', $num($t['orders']), null, null],
                    ['Peso del primero', $pct($t['top_share']), null, null],
                ] as [$rot, $valor, $a, $b])
                    <td><div class="kpi"><small>{{ $rot }}</small><b>{{ $valor }}</b><span class="{{ $a === null ? 'gris' : $tono($a, $b) }}">{{ $a === null ? 'en el periodo' : $var($a, $b) }}</span></div></td>
                @endforeach
            </tr></table>
            <div class="tabla"><table>
                <thead><tr><th>Negocio</th><th>Pedidos</th><th>Entregados</th><th>Cancelados</th><th>Ventas</th><th>Ticket</th></tr></thead>
                @forelse (array_slice($r['businesses'] ?? [], 0, 40) as $b)
                    <tr><td>{{ $b['name'] }} <span class="gris">· {{ $b['municipality'] }}</span></td><td>{{ $num($b['orders']) }}</td><td>{{ $num($b['delivered']) }}</td><td>{{ $num($b['cancelled']) }}</td><td>{{ $pesos($b['revenue']) }}</td><td>{{ $pesos($b['avg_ticket']) }}</td></tr>
                @empty
                    <tr><td colspan="6">Sin negocios con pedidos</td></tr>
                @endforelse
            </table></div>
            @if (count($r['businesses'] ?? []) > 40)<p class="nota">Se muestran los 40 primeros; el Excel trae todos.</p>@endif
        @elseif ($clave === 'complexes')
            <table class="kpis"><tr>
                @foreach ([
                    ['Conjuntos', $num($t['complexes'])], ['Entregas', $num($t['delivered'])],
                    ['Comisión', $pesos($t['commission'])], ['Domicilios', $pesos($t['delivery_revenue'])],
                    ['Entre vecinos', $num($t['between_neighbors'] ?? 0)],
                ] as [$rot, $valor])
                    <td><div class="kpi"><small>{{ $rot }}</small><b>{{ $valor }}</b><span class="gris">en el periodo</span></div></td>
                @endforeach
            </tr></table>
            <div class="tabla"><table>
                <thead><tr><th>Conjunto</th><th>Entregas</th><th>Compradores</th><th>Comisión</th><th>Domicilios</th><th>Entre vecinos</th></tr></thead>
                @forelse ($r['complexes'] ?? [] as $c)
                    <tr><td>{{ $c['name'] }}</td><td>{{ $num($c['delivered']) }}</td><td>{{ $num($c['buyers']) }}</td><td>{{ $pesos($c['commission']) }}</td><td>{{ $pesos($c['delivery_revenue']) }}</td><td>{{ $num($c['between_neighbors'] ?? 0) }}</td></tr>
                @empty
                    <tr><td colspan="6">Sin entregas en conjuntos</td></tr>
                @endforelse
            </table></div>
        @endif
    @endforeach

    <x-pdf.aviso tono="ojo" titulo="Cómo se contó">
        Cifras tomadas de los mismos reportes del panel el {{ $generado }}. Cada una se compara con un periodo de igual número de días, justo antes: del {{ $fecha($p['desde_anterior']) }} al {{ $fecha($p['hasta_anterior']) }}.
    </x-pdf.aviso>
</body>
</html>
