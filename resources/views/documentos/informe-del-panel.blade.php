{{--
    INFORME DE LOS REPORTES DEL PANEL, EN PDF

    Mismo papel que el informe de inversionistas: membrete con el logo en cada página,
    burbujas de la marca al fondo y cada cifra frente al periodo anterior. Por sección,
    primero «Lo que dicen las cifras» (para decidir) y después el detalle.
--}}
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
    $archivoLogo = resource_path('marca/logotipo.png');
    $logo = is_file($archivoLogo) ? 'data:image/png;base64,' . base64_encode(file_get_contents($archivoLogo)) : null;
    $generado = Carbon::parse($d['generado'])->locale('es')->isoFormat('D [de] MMMM [de] YYYY, h:mm a');
    $iconoTono = ['bien' => '▲', 'mal' => '▼', 'ojo' => '!', 'info' => '•'];
    $primera = true;
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 96px 34px 52px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10.5px; color: #1f2333; line-height: 1.45; }
        .burbuja { position: fixed; border-radius: 50%; z-index: -1; }
        .b1 { width: 420px; height: 420px; top: -150px; right: -170px; background: #6D5DFC; opacity: 0.07; }
        .b2 { width: 260px; height: 260px; top: 300px; left: -150px; background: #FF6B5B; opacity: 0.06; }
        .b3 { width: 340px; height: 340px; bottom: -160px; right: 40px; background: #1B1464; opacity: 0.05; }
        .b4 { width: 120px; height: 120px; top: 520px; right: -40px; background: #F5A524; opacity: 0.07; }
        .membrete { position: fixed; top: -78px; left: 0; right: 0; height: 60px; border-bottom: 2px solid #1B1464; }
        .membrete table td { border: 0; padding: 0; vertical-align: middle; }
        .membrete img { height: 50px; }
        .membrete .doc { text-align: right; }
        .membrete .doc b { display: block; font-size: 13px; color: #1B1464; }
        .membrete .doc span { display: block; font-size: 8.5px; color: #6E6C88; }
        .pie { position: fixed; bottom: -36px; left: 0; right: 0; height: 18px; border-top: 1px solid #DCDAEA; padding-top: 5px; font-size: 8px; color: #8A88A3; }
        h1 { font-size: 20px; color: #1B1464; margin: 0 0 2px; }
        .alcance { color: #4A4867; font-size: 11px; }
        .generado { color: #8A88A3; font-size: 9px; font-style: italic; margin-top: 2px; }
        h2 { font-size: 14px; color: #1B1464; border-bottom: 2px solid #1B1464; padding-bottom: 3px; margin: 16px 0 8px; }
        h3 { font-size: 11px; color: #1B1464; margin: 12px 0 6px; }
        table { width: 100%; border-collapse: collapse; }
        th { background: #1B1464; color: #fff; font-size: 9.5px; padding: 5px 6px; text-align: right; }
        th:first-child { text-align: left; }
        td { border-bottom: 1px solid #E4E2F0; padding: 4px 6px; text-align: right; }
        td:first-child { text-align: left; }
        .kpis td { border: 0; padding: 0 4px 6px 0; width: 25%; vertical-align: top; text-align: left; }
        .kpi { border: 1px solid #DCDAEA; border-radius: 6px; padding: 8px 10px; background: #fff; }
        .kpi small { display: block; color: #6E6C88; font-size: 9px; }
        .kpi b { display: block; font-size: 15px; color: #1B1464; margin: 2px 0; }
        .kpi span { font-size: 8.5px; }
        .sube { color: #1F7A4D; } .baja { color: #B23A2B; } .gris { color: #8A88A3; }
        .lectura { border: 1px solid #DCDAEA; border-left: 4px solid #1B1464; border-radius: 6px; background: #fff; padding: 8px 12px; margin-bottom: 8px; }
        .lectura b.t { display: block; color: #1B1464; font-size: 10.5px; margin-bottom: 4px; }
        .lectura table td { border: 0; padding: 2px 0; text-align: left; vertical-align: top; }
        .lectura td.ico { width: 16px; font-weight: bold; }
        .t-bien { color: #1F7A4D; } .t-mal { color: #B23A2B; } .t-ojo { color: #B7791F; } .t-info { color: #4A4867; }
        .barras td { border: 0; padding: 0 1px; vertical-align: bottom; text-align: center; height: 70px; }
        .barra { background: #6D5DFC; width: 100%; }
        .barras-eje td { border: 0; padding: 2px 0 0; font-size: 6.5px; color: #8A88A3; text-align: center; }
        .nota { color: #6E6C88; font-size: 8.5px; font-style: italic; margin-top: 6px; }
        .salto { page-break-before: always; }
        .junto { page-break-inside: avoid; }
    </style>
</head>
<body>
    <div class="burbuja b1"></div><div class="burbuja b2"></div><div class="burbuja b3"></div><div class="burbuja b4"></div>
    <div class="membrete">
        <table><tr>
            <td>@if ($logo)<img src="{{ $logo }}" alt="VeciPa'Ya">@else<b>VeciPa'Ya</b>@endif</td>
            <td class="doc">
                <b>{{ $d['titulo'] }}</b>
                <span>Del {{ $fecha($p['desde']) }} al {{ $fecha($p['hasta']) }}</span>
                <span>Generado el {{ $generado }}</span>
            </td>
        </tr></table>
    </div>
    <div class="pie">Uso interno del equipo de VeciPa'Ya · Las cifras salen de los mismos reportes del panel</div>

    <h1>{{ $d['titulo'] }}</h1>
    <div class="alcance">{{ InformeDelPanel::alcance($d) }}</div>
    <div class="generado">Comparado con el {{ $fecha($p['desde_anterior']) }} – {{ $fecha($p['hasta_anterior']) }}</div>

    @foreach ($s as $clave => $r)
        @if (! $primera)<div class="salto"></div>@endif
        @php $primera = false; $t = $r['totals'] ?? []; $antes = $r['previous'] ?? []; @endphp
        <h2>{{ InformeDelPanel::SECCIONES[$clave] }}</h2>

        @if (count($r['lectura']))
            <div class="lectura junto">
                <b class="t">Lo que dicen las cifras</b>
                <table>
                    @foreach ($r['lectura'] as $frase)
                        <tr><td class="ico t-{{ $frase['tono'] }}">{{ $iconoTono[$frase['tono']] ?? '•' }}</td><td>{{ $frase['texto'] }}</td></tr>
                    @endforeach
                </table>
            </div>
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
                        <td>{{ $i % max(1, intdiv(count($serie), 6)) === 0 ? $dia['label'] : '' }}</td>
                    @endforeach
                </tr></table>
            @endif
            <h3>De dónde sale la plata</h3>
            <table class="junto">
                <tr><th>Concepto</th><th>Este periodo</th><th>Periodo anterior</th><th>Variación</th></tr>
                @foreach ([
                    ['Ventas de productos (subtotal)', 'subtotal'], ['Domicilios cobrados', 'delivery_fees'],
                    ['Para los domiciliarios', 'courier_earnings'], ['Descuentos', 'discounts'], ['Neto para los negocios', 'business_net'],
                ] as [$rot, $k])
                    <tr><td>{{ $rot }}</td><td>{{ $pesos($t[$k] ?? 0) }}</td><td>{{ $pesos($antes[$k] ?? 0) }}</td><td class="{{ $tono($t[$k] ?? 0, $antes[$k] ?? 0, $k !== 'discounts') }}">{{ $var($t[$k] ?? 0, $antes[$k] ?? 0) }}</td></tr>
                @endforeach
            </table>
            <h3>Por canal</h3>
            <table class="junto">
                <tr><th>Canal</th><th>Pedidos</th><th>Ventas</th></tr>
                @foreach ($r['channels'] ?? [] as $c)
                    <tr><td>{{ $c['label'] }}</td><td>{{ $num($c['orders']) }}</td><td>{{ $pesos($c['revenue']) }}</td></tr>
                @endforeach
            </table>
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
            <h3>Productos más vendidos</h3>
            <table class="junto">
                <tr><th>Producto</th><th>Unidades</th><th>Ventas</th></tr>
                @forelse ($r['top_products'] ?? [] as $x)
                    <tr><td>{{ $x['name'] }}</td><td>{{ $num($x['sold']) }}</td><td>{{ $pesos($x['revenue']) }}</td></tr>
                @empty
                    <tr><td colspan="3">Sin ventas en el periodo</td></tr>
                @endforelse
            </table>
            <h3>Por categoría</h3>
            @php $totalCat = array_sum(array_map(fn ($c) => (float) $c['revenue'], $r['by_category'] ?? [])); @endphp
            <table class="junto">
                <tr><th>Categoría</th><th>Unidades</th><th>Ventas</th><th>% de las ventas</th></tr>
                @forelse ($r['by_category'] ?? [] as $c)
                    <tr><td>{{ $c['name'] }}</td><td>{{ $num($c['units']) }}</td><td>{{ $pesos($c['revenue']) }}</td><td>{{ $totalCat > 0 ? $pct((float) $c['revenue'] / $totalCat * 100) : '—' }}</td></tr>
                @empty
                    <tr><td colspan="4">Sin ventas en el periodo</td></tr>
                @endforelse
            </table>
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
            <table>
                <tr><th>Domiciliario</th><th>Entregas</th><th>Min. promedio</th><th>A tiempo</th><th>Tarde</th><th>Ganó</th></tr>
                @forelse ($r['couriers'] ?? [] as $c)
                    <tr><td>{{ $c['name'] }}</td><td>{{ $num($c['delivered']) }}</td><td>{{ $num($c['avg_minutes'], 1) }}</td><td>{{ $pct($c['on_time_rate']) }}</td><td>{{ $num($c['late']) }}</td><td>{{ $pesos($c['earnings']) }}</td></tr>
                @empty
                    <tr><td colspan="6">Sin entregas en el periodo</td></tr>
                @endforelse
            </table>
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
            <table>
                <tr><th>Negocio</th><th>Pedidos</th><th>Entregados</th><th>Cancelados</th><th>Ventas</th><th>Ticket</th></tr>
                @forelse (array_slice($r['businesses'] ?? [], 0, 40) as $b)
                    <tr><td>{{ $b['name'] }} <span class="gris">· {{ $b['municipality'] }}</span></td><td>{{ $num($b['orders']) }}</td><td>{{ $num($b['delivered']) }}</td><td>{{ $num($b['cancelled']) }}</td><td>{{ $pesos($b['revenue']) }}</td><td>{{ $pesos($b['avg_ticket']) }}</td></tr>
                @empty
                    <tr><td colspan="6">Sin negocios con pedidos</td></tr>
                @endforelse
            </table>
            @if (count($r['businesses'] ?? []) > 40)<p class="nota">Se muestran los 40 primeros; el Excel trae todos.</p>@endif
        @elseif ($clave === 'complexes')
            <table class="kpis"><tr>
                @foreach ([
                    ['Conjuntos', $num($t['complexes'])], ['Entregas', $num($t['delivered'])],
                    ['Comisión', $pesos($t['commission'])], ['Domicilios', $pesos($t['delivery_revenue'])],
                ] as [$rot, $valor])
                    <td><div class="kpi"><small>{{ $rot }}</small><b>{{ $valor }}</b><span class="gris">en el periodo</span></div></td>
                @endforeach
            </tr></table>
            <table>
                <tr><th>Conjunto</th><th>Entregas</th><th>Compradores</th><th>Comisión</th><th>Domicilios</th></tr>
                @forelse ($r['complexes'] ?? [] as $c)
                    <tr><td>{{ $c['name'] }}</td><td>{{ $num($c['delivered']) }}</td><td>{{ $num($c['buyers']) }}</td><td>{{ $pesos($c['commission']) }}</td><td>{{ $pesos($c['delivery_revenue']) }}</td></tr>
                @empty
                    <tr><td colspan="5">Sin entregas en conjuntos</td></tr>
                @endforelse
            </table>
        @endif
    @endforeach
</body>
</html>
