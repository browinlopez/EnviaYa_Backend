{{-- Informe para inversionistas: las mismas cifras del Excel y del panel, con portada, contenido y un capítulo por tema. Solo agregados. --}}
@php
    use Carbon\Carbon;

    $pesos = fn ($v) => $v === null ? '—' : '$ ' . number_format((float) $v, 0, ',', '.');
    $num = fn ($v, $dec = 0) => $v === null ? '—' : number_format((float) $v, $dec, ',', '.');
    $pct = fn ($v) => $v === null ? '—' : number_format((float) $v, 1, ',', '.') . ' %';
    $var = function ($v) {
        if ($v === null) return 'sin base';
        $signo = $v > 0 ? '+' : ($v < 0 ? '−' : '');
        return $signo . number_format(abs((float) $v), 1, ',', '.') . ' %';
    };
    $tono = fn ($v) => $v === null ? 'gris' : ($v > 0 ? 'sube' : ($v < 0 ? 'baja' : 'gris'));
    $fecha = fn ($f) => Carbon::parse($f)->locale('es')->isoFormat('D MMM YYYY');

    $p = $d['periodo'];
    $r = $d['resumen']['cifras'];
    $n = $d['negocios'];
    $e = $d['expansion'];
    $u = $d['usuarios']['cifras'];
    $o = $d['operacion'];
    // La plata total va solo con el interruptor `inversionista.ver_ingresos`; el ticket, siempre.
    $conPlata = (bool) ($d['ver_ingresos'] ?? false);
    $i = $d['ingresos']['cifras'] ?? null;

    $generado = Carbon::parse($d['generado'])->locale('es')->isoFormat('D [de] MMMM [de] YYYY, h:mm a');
    $paginas ??= [];
    $diaDeHoy = Carbon::parse($d['generado'])->locale('es')->isoFormat('D [de] MMMM [de] YYYY');
    $alcance = 'Del ' . $fecha($p['desde']) . ' al ' . $fecha($p['hasta']) . ' · ' . ($d['alcance']['ciudad'] ?? 'Todas las ciudades') . ' · ' . ($d['alcance']['tipo'] ?? 'Todos los tipos de negocio');
    $capitulos = array_values(array_filter(['Las cifras clave', 'Negocios', 'Expansión por ciudad', 'Usuarios', 'Operación', $conPlata ? 'Ingresos' : null, 'Mes a mes']));
    $numero = array_flip($capitulos);
    $cap = fn ($titulo) => $numero[$titulo] + 1;
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <x-pdf.estilos />
</head>
<body>
    <x-pdf.portada
        etiqueta="Inversión · Resumen ejecutivo"
        titulo="Así va VeciPa'Ya"
        :bajada="$alcance . '. Cada cifra se compara con el periodo anterior de igual número de días.'"
        :fecha="$diaDeHoy"
        para="MARCAVA GROUP S.A.S."
        publico="Solo cifras agregadas"
        :personajes="['dueno-mostrador', 'domi-moto']"
    />
    <x-pdf.contenido :capitulos="$capitulos" :paginas="$paginas" />

    <x-pdf.capitulo :n="$cap('Las cifras clave')" titulo="Las cifras clave" personaje="el-tablero" bajada="Lo más importante del periodo, frente al periodo anterior." />
    <table class="kpis">
        <tr>
            @foreach ([
                ['Negocios activos', $num($r['negocios_activos']['valor']), $r['negocios_activos']['variacion']],
                ['Usuarios registrados', $num($r['usuarios_registrados']['valor']), $r['usuarios_registrados']['variacion']],
                ['Pedidos realizados', $num($r['pedidos']['valor']), $r['pedidos']['variacion']],
                ['Ticket promedio', $pesos($r['ticket_promedio']['valor']), $r['ticket_promedio']['variacion']],
            ] as [$rot, $valor, $v])
                <td><div class="kpi"><small>{{ $rot }}</small><b>{{ $valor }}</b><span class="{{ $tono($v) }}">{{ $var($v) }} vs. antes</span></div></td>
            @endforeach
        </tr>
    </table>
    <table class="kpis">
        <tr>
            @foreach ([
                ...($conPlata ? [
                    ['Ventas totales', $pesos($i['ventas']['valor']), $i['ventas']['variacion']],
                    ['Ingreso de la plataforma', $pesos($i['ingreso']['valor']), $i['ingreso']['variacion']],
                ] : [
                    ['Compradores activos', $num($u['activos']['valor']), $u['activos']['variacion']],
                    ['Pedidos por comprador', $num($u['pedidos_por_comprador']['valor'], 1), $u['pedidos_por_comprador']['variacion']],
                ]),
                ['Entregas a tiempo', $pct($o['cifras']['a_tiempo']['valor']), $o['cifras']['a_tiempo']['variacion']],
                ['Recompra', $pct($u['recompra']['valor']), $u['recompra']['variacion']],
            ] as [$rot, $valor, $v])
                <td><div class="kpi"><small>{{ $rot }}</small><b>{{ $valor }}</b><span class="{{ $tono($v) }}">{{ $var($v) }} vs. antes</span></div></td>
            @endforeach
        </tr>
    </table>

    <x-pdf.capitulo :n="$cap('Negocios')" titulo="Negocios" personaje="dueno-mostrador" bajada="Qué tipos de negocio venden y cuánto tardan en arrancar." />
    <div class="tabla"><table>
        <thead><tr><th>Tipo</th><th>Negocios activos</th><th>Pedidos</th>@if ($conPlata)<th>Ventas</th>@endif<th>% de las ventas</th></tr></thead>
        @foreach ($n['por_tipo'] as $t)
            <tr><td>{{ $t['nombre'] }}</td><td>{{ $num($t['negocios']) }}</td><td>{{ $num($t['pedidos']) }}</td>@if ($conPlata)<td>{{ $pesos($t['ventas']) }}</td>@endif<td>{{ $pct($t['participacion_ventas']) }}</td></tr>
        @endforeach
    </table></div>
    <div class="tabla"><table>
        <thead><tr><th>Indicador</th><th>Valor</th></tr></thead>
        <tr><td>Negocios con al menos una venta</td><td>{{ $num($n['actividad']['con_ventas']['valor']) }} de {{ $num($n['actividad']['activos']['valor']) }} ({{ $pct($n['actividad']['porcentaje_con_ventas']) }})</td></tr>
        <tr><td>Negocios nuevos en el periodo</td><td>{{ $num($n['actividad']['nuevos']) }}</td></tr>
        <tr><td>Días del alta a la primera venta (promedio)</td><td>{{ $num($n['arranque']['promedio_dias'], 1) }} ({{ $num($n['arranque']['medidos']) }} medidos)</td></tr>
    </table></div>

    <x-pdf.capitulo :n="$cap('Expansión por ciudad')" titulo="Expansión por ciudad" personaje="el-mapa" />
    <div class="tabla"><table>
        <thead><tr><th>Ciudad</th><th>Negocios</th><th>Conjuntos</th><th>Pedidos</th>@if ($conPlata)<th>Ventas</th>@endif<th>Compradores</th></tr></thead>
        @forelse ($e['por_ciudad'] as $c)
            <tr><td>{{ $c['ciudad'] }}@if ($c['departamento']) <span class="gris">· {{ $c['departamento'] }}</span>@endif</td><td>{{ $num($c['negocios']) }}</td><td>{{ $num($c['conjuntos']) }}</td><td>{{ $num($c['pedidos']) }}</td>@if ($conPlata)<td>{{ $pesos($c['ventas']) }}</td>@endif<td>{{ $num($c['compradores']) }}</td></tr>
        @empty
            <tr><td colspan="{{ $conPlata ? 6 : 5 }}">Sin presencia todavía</td></tr>
        @endforelse
    </table></div>

    <x-pdf.capitulo :n="$cap('Usuarios')" titulo="Usuarios" personaje="vecino" :salto="true" bajada="Quién se registra, quién compra y quién vuelve." />
    <div class="tabla"><table>
        <thead><tr><th>Indicador</th><th>Este periodo</th><th>Periodo anterior</th><th>Variación</th></tr></thead>
        @foreach ([
            ['Usuarios registrados', $u['registrados'], $num],
            ['Usuarios nuevos', $u['nuevos'], $num],
            ['Compradores activos', $u['activos'], $num],
            ['Recompra (2 o más pedidos)', $u['recompra'], $pct],
            ['Pedidos por comprador activo', $u['pedidos_por_comprador'], fn ($v) => $num($v, 1)],
        ] as [$rot, $cifra, $fmt])
            <tr><td>{{ $rot }}</td><td>{{ $fmt($cifra['valor']) }}</td><td>{{ $fmt($cifra['anterior']) }}</td><td class="{{ $tono($cifra['variacion']) }}">{{ $var($cifra['variacion']) }}</td></tr>
        @endforeach
        <tr><td>Viven en un conjunto</td><td>{{ $num($u['en_conjuntos']['valor']) }}</td><td colspan="2">{{ $pct($u['en_conjuntos']['porcentaje']) }} de los registrados</td></tr>
    </table></div>

    <x-pdf.capitulo :n="$cap('Operación')" titulo="Operación" personaje="domi-moto" bajada="Tiempos de entrega y la flota de domiciliarios." />
    <div class="tabla"><table>
        <thead><tr><th>Indicador</th><th>Este periodo</th><th>Periodo anterior</th><th>Variación</th></tr></thead>
        @foreach ([
            ['Minutos en camino (promedio)', $o['cifras']['minutos_en_camino'], fn ($v) => $num($v, 1)],
            ['Minutos de punta a punta (promedio)', $o['cifras']['minutos_totales'], fn ($v) => $num($v, 1)],
            ['Entregas a tiempo', $o['cifras']['a_tiempo'], $pct],
            ['Pedidos cancelados', $o['cifras']['porcentaje_cancelados'], $pct],
            ['Domiciliarios activos', $o['cifras']['domiciliarios_activos'], $num],
            ['Pedidos por domiciliario', $o['cifras']['pedidos_por_domiciliario'], fn ($v) => $num($v, 1)],
        ] as [$rot, $cifra, $fmt])
            <tr><td>{{ $rot }}</td><td>{{ $fmt($cifra['valor']) }}</td><td>{{ $fmt($cifra['anterior']) }}</td><td class="{{ $tono($cifra['variacion']) }}">{{ $var($cifra['variacion']) }}</td></tr>
        @endforeach
        <tr><td>Domiciliarios disponibles ahora</td><td>{{ $num($o['flota']['disponibles']) }}</td><td colspan="2">de {{ $num($o['flota']['habilitados']) }} habilitados</td></tr>
    </table></div>

    @if ($conPlata)
    <x-pdf.capitulo :n="$cap('Ingresos')" titulo="Ingresos" personaje="dinero-giro-pagado" :salto="true" />
    <div class="tabla"><table>
        <thead><tr><th>Indicador</th><th>Este periodo</th><th>Periodo anterior</th><th>Variación</th></tr></thead>
        @foreach ([
            ['Ventas totales', $i['ventas'], $pesos],
            ['Comisiones de los negocios', $i['comisiones'], $pesos],
            ['Margen de los domicilios', $i['margen_domicilio'], $pesos],
            ['Ingreso de la plataforma', $i['ingreso'], $pesos],
            ['Comisión efectiva (de cada $100)', $i['take_rate'], $pct],
            ['Subsidios al domicilio', $i['subsidios'], $pesos],
        ] as [$rot, $cifra, $fmt])
            <tr><td>{{ $rot }}</td><td>{{ $fmt($cifra['valor']) }}</td><td>{{ $fmt($cifra['anterior']) }}</td><td class="{{ $tono($cifra['variacion']) }}">{{ $var($cifra['variacion']) }}</td></tr>
        @endforeach
    </table></div>
    <x-pdf.aviso tono="saber" titulo="Cómo se calcula el ingreso">
        Ingreso = comisiones + margen de los domicilios (lo que pagó el comprador por el domicilio menos lo que se lleva el domiciliario). Los subsidios ya están descontados de ese margen: se informan aparte, no se restan dos veces.
    </x-pdf.aviso>
    @endif

    <x-pdf.capitulo :n="$cap('Mes a mes')" titulo="Mes a mes" personaje="contabilidad" />
    @php
        $ing = collect($d['ingresos']['meses'] ?? [])->keyBy('mes');
        $act = collect($d['usuarios']['meses'])->keyBy('mes');
        // Los meses de antes del primer movimiento no dicen nada: en papel
        // solo ocupan media hoja de ceros.
        $meses = collect($d['resumen']['meses'])
            ->skipUntil(fn ($m) => $m['pedidos'] > 0 || $m['negocios_nuevos'] > 0 || $m['usuarios_nuevos'] > 0)
            ->values();
        if ($meses->isEmpty()) {
            $meses = collect($d['resumen']['meses'])->take(-1);
        }
    @endphp
    <div class="tabla"><table>
        <thead><tr><th>Mes</th><th>Pedidos</th>@if ($conPlata)<th>Ventas</th><th>Ingreso</th>@endif<th>Compradores activos</th><th>Negocios nuevos</th><th>Usuarios nuevos</th></tr></thead>
        @foreach ($meses as $m)
            <tr>
                <td>{{ $m['etiqueta'] }} {{ $m['anio'] }}@if ($m['en_curso']) <span class="gris">(en curso)</span>@endif</td>
                <td>{{ $num($m['pedidos']) }}</td>
                @if ($conPlata)
                <td>{{ $pesos($m['ventas']) }}</td>
                <td>{{ $pesos($ing[$m['mes']]['ingreso'] ?? 0) }}</td>
                @endif
                <td>{{ $num($act[$m['mes']]['activos'] ?? 0) }}</td>
                <td>{{ $num($m['negocios_nuevos']) }}</td>
                <td>{{ $num($m['usuarios_nuevos']) }}</td>
            </tr>
        @endforeach
    </table></div>
    <x-pdf.aviso tono="ojo" titulo="Cómo se contó">
        Pedido = entregado y con el pago confirmado. Negocio activo = visible en la app. Usuario registrado = cuenta de comprador. El periodo anterior es uno de igual número de días, justo antes. Generado el {{ $generado }}; comparado con el {{ $fecha($p['desde_anterior']) }} – {{ $fecha($p['hasta_anterior']) }}. Solo cifras agregadas, sin datos de personas.
    </x-pdf.aviso>
</body>
</html>
