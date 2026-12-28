{{-- El cierre de un día tal como quedó al cerrarlo: todo sale de la foto, nada de consultas vivas. --}}
@php
    $pesos = fn ($v) => '$ ' . number_format((float) $v, 0, ',', '.');
    // Sin conteo (cierre generado después) no hay contado ni diferencia: se ve una raya, no un cero.
    $talVez = fn ($v) => $v === null ? '—' : $pesos($v);
    $generado = (bool) ($cierre['generado'] ?? false);
    $hora = fn ($t) => $t ? \Carbon\Carbon::parse($t)->setTimezone('America/Bogota')->locale('es')->isoFormat('h:mm a') : '—';
    $fecha = \Carbon\Carbon::parse($cierre['fecha'])->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY');
    $estado = ['cuadro' => 'Cuadró', 'falto' => 'Faltó', 'sobro' => 'Sobró', 'sin_contar' => 'Sin contar · generado después'][$cierre['estado']] ?? $cierre['estado'];
    $formas = ['efectivo' => 'Efectivo', 'qr' => 'QR o datáfono', 'en_linea' => 'En la app', 'fiado' => 'Fiado'];
    $caja = $foto['caja'] ?? [];
    $mostrador = $foto['mostrador'] ?? [];
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <x-pdf.estilos />
    <style>
        h1 { font-size: 17pt; color: #1b1464; margin: 14pt 0 2pt; }
        h2 { font-size: 11pt; color: #1b1464; margin: 16pt 0 6pt; }
        .bajada { color: #575e6b; margin: 0 0 6pt; }
        .der { text-align: right; }
        .chip { display: inline-block; padding: 2pt 8pt; border-radius: 8pt; font-weight: bold; font-size: 8pt; }
        .cuadro { background: #e7f6ee; color: #0f7a43; }
        .falto { background: #feecec; color: #b42318; }
        .sobro { background: #fff4e0; color: #9a5b00; }
        .sin_contar { background: #eef0f4; color: #575e6b; }
    </style>
</head>
<body>

<x-pdf.membrete titulo="Cierre del día" :detalle="$tienda" />

<h1>{{ ucfirst($fecha) }}</h1>
<p class="bajada">
    @if ($generado)
        Generado después, a nombre de {{ $cierre['quien'] ?? '—' }}
    @else
        Cerró {{ $cierre['quien'] ?? '—' }} a las {{ $hora($cierre['at']) }}
    @endif
    · <span class="chip {{ $cierre['estado'] }}">{{ $estado }}</span>
</p>

<table class="kpis"><tr>
    <td><div class="kpi"><small>Ventas del día</small><b>{{ $pesos($foto['ventas'] ?? 0) }}</b><span class="gris">{{ (int) ($foto['pedidos_entregados'] ?? 0) }} pedidos entregados</span></div></td>
    <td><div class="kpi"><small>Debía haber en caja</small><b>{{ $pesos($cierre['esperado']) }}</b><span class="gris">efectivo</span></div></td>
    <td><div class="kpi"><small>Contó</small><b>{{ $talVez($cierre['contado']) }}</b><span class="gris">{{ $generado ? 'la caja no se contó' : 'diferencia ' . $pesos($cierre['diferencia']) }}</span></div></td>
</tr></table>

@if ($cierre['nota'])
    <x-pdf.aviso tono="{{ $generado || $cierre['diferencia'] == 0 ? 'saber' : 'ojo' }}" titulo="{{ $generado ? 'Cierre generado' : 'Nota de quien cerró' }}">{{ $cierre['nota'] }}</x-pdf.aviso>
@endif

<h2>La caja</h2>
<div class="tabla"><table>
    <tbody>
        <tr><td>Base con la que abrió</td><td class="der">{{ $pesos($caja['base'] ?? 0) }}</td></tr>
        <tr><td>Pedidos recogidos en la tienda</td><td class="der">{{ $pesos($caja['pedidos_recogidos'] ?? 0) }}</td></tr>
        <tr><td>Recibido de domiciliarios</td><td class="der">{{ $pesos($caja['recibido_de_domiciliarios'] ?? 0) }}</td></tr>
        <tr><td>Mostrador en efectivo</td><td class="der">{{ $pesos($caja['mostrador_efectivo'] ?? 0) }}</td></tr>
        <tr><td><b>Debía haber</b></td><td class="der"><b>{{ $pesos($caja['debes_tener'] ?? 0) }}</b></td></tr>
        <tr><td>Pendiente de domiciliarios</td><td class="der">{{ $pesos($caja['pendiente_domiciliarios'] ?? 0) }}</td></tr>
    </tbody>
</table></div>

<h2>Cómo pagaron</h2>
<div class="tabla"><table>
    <thead><tr><th>Forma</th><th class="der">Pedidos</th><th class="der">Total</th></tr></thead>
    <tbody>
        @foreach ($formas as $clave => $nombre)
            <tr>
                <td>{{ $nombre }}</td>
                <td class="der">{{ count($foto['por_forma'][$clave]['pedidos'] ?? []) }}</td>
                <td class="der">{{ $pesos($foto['por_forma'][$clave]['total'] ?? 0) }}</td>
            </tr>
        @endforeach
        <tr>
            <td>Mostrador</td>
            <td class="der">{{ (int) ($mostrador['ventas'] ?? 0) }}</td>
            <td class="der">{{ $pesos($mostrador['total'] ?? 0) }}</td>
        </tr>
    </tbody>
</table></div>

@if (! empty($foto['pedidos']))
    <h2>Pedidos entregados</h2>
    <div class="tabla"><table>
        <thead><tr><th>Pedido</th><th>Forma</th><th class="der">Valor</th><th class="der">Cobrado</th></tr></thead>
        <tbody>
            @foreach ($foto['pedidos'] as $p)
                <tr>
                    <td>#{{ $p['order_id'] }}</td>
                    <td>{{ $formas[$p['forma']] ?? $p['forma'] }}</td>
                    <td class="der">{{ $pesos($p['valor']) }}</td>
                    <td class="der">{{ $pesos($p['cobrado']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table></div>
@endif

@if (count($cierres_del_dia) > 1)
    <h2>Cierres de ese día</h2>
    <p class="bajada">Se cerró {{ count($cierres_del_dia) }} veces; vale el último.</p>
    <div class="tabla"><table>
        <thead><tr><th>Hora</th><th>Cerró</th><th class="der">Contó</th><th class="der">Diferencia</th><th>Nota</th></tr></thead>
        <tbody>
            @foreach ($cierres_del_dia as $c)
                <tr>
                    <td>{{ $hora($c['at']) }}</td>
                    <td>{{ $c['quien'] ?? '—' }}</td>
                    <td class="der">{{ $talVez($c['contado']) }}</td>
                    <td class="der">{{ $talVez($c['diferencia']) }}</td>
                    <td>{{ $c['nota'] ?? '' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table></div>
@endif

@if (! empty($cambios))
    <x-pdf.aviso tono="ojo" titulo="Lo que cambió después de cerrar">
        @foreach ($cambios as $c)
            @php $v = fn ($x) => $c['campo'] === 'pedidos_entregados' ? (int) $x : $pesos($x); @endphp{{ $c['rotulo'] }}: {{ $v($c['antes']) }} al cerrar, {{ $v($c['ahora']) }} hoy.@if (! $loop->last)<br>@endif
        @endforeach
    </x-pdf.aviso>
@endif

</body>
</html>
