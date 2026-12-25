{{--
    COMPROBANTE DE UN PEDIDO ENTREGADO

    Media carta: es un comprobante de entrega, no un contrato. Con la escala de
    abajo caben unos veinte renglones en la hoja; un pedido más largo pasa a una
    segunda página, que es preferible a esconderle renglones a un documento que
    sirve de constancia de lo que se cobró.

    LA ESCALA IMPORTA. Estuvo en 8,5 px de cuerpo y 7 px en los rótulos, que
    sobre una hoja de 5,5 pulgadas es ilegible en pantalla —el visor la encaja al
    60 % y no se distingue el importe— y justo en el límite de lo imprimible.
    Cabía más información por hoja y no servía de nada, porque nadie podía
    leerla. Ahora el cuerpo va en 11 px: ocupa más y se lee.

    Todo sale del `snapshot`, que es la foto de los datos al emitir. Nada de
    consultas vivas: si el negocio cambió de nombre en junio, la factura de
    marzo tiene que seguir diciendo lo de marzo.

    NO dice "factura electrónica" ni lleva CUFE ni resolución de la DIAN, porque
    no lo es. Llamarlo así sería afirmar algo que no está pasando, y con la DIAN
    eso tiene consecuencias.
--}}
@php
    $pesos = fn ($v) => '$ ' . number_format((float) $v, 0, ',', '.');
    $negocio = $snapshot['negocio'] ?? [];
    $comprador = $snapshot['comprador'] ?? [];
    $entrega = $snapshot['entrega'] ?? [];
    $renglones = $snapshot['renglones'] ?? [];
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <x-pdf.estilos margen="22pt 22pt 24pt 22pt" />
    <style>
        body { font-size: 8.4pt; }
        .encabezado { border-bottom: 1px solid #d7d4f0; padding-bottom: 8pt; }
        .numero { font-size: 13pt; font-weight: 800; color: #1b1464; }
        .tenue { color: #575e6b; }
        .micro { font-size: 7pt; }
        table { width: 100%; border-collapse: collapse; }
        .partes td { vertical-align: top; padding: 9pt 0 0; width: 50%; }
        .rotulo { font-size: 6.6pt; text-transform: uppercase; letter-spacing: 0.8pt; color: #6c5ce7; font-weight: bold; padding-bottom: 2pt; }
        .tabla { margin-top: 10pt; }
        .tabla td:first-child { font-weight: normal; }
        .tabla td { padding: 4pt 7pt; }
        .tabla th { padding: 6pt 7pt; }
        .der { text-align: right; }
        .totales { margin-top: 8pt; }
        .totales td { padding: 2pt 4pt; }
        .total-final td { border-top: 1px solid #d7d4f0; font-weight: 800; color: #1b1464; font-size: 11.5pt; padding-top: 5pt; }
        .anulada { margin-top: 10pt; padding: 7pt 9pt; border: 1px solid #f3b4ae; background: #feecec; color: #b42318; border-radius: 9pt; font-weight: bold; text-align: center; }
        .aviso { margin-top: 12pt; padding: 8pt 10pt; font-size: 7pt; }
        .aviso .ico { width: 28pt; }
        .aviso .ico div { width: 20pt; height: 20pt; padding-top: 3.5pt; border-radius: 6pt; }
        .aviso .ico img { width: 11pt; height: 11pt; }
    </style>
</head>
<body>

<table class="encabezado">
    <tr>
        {{--
            SIN EL ENCABEZADO DE LA PLATAFORMA.

            Acá iban la marca, la razón social y el NIT de VeciPa'Ya, y no
            corresponden: quien vende es el negocio, y sus datos están abajo
            en "Vendido por". La plataforma solo intermedia; encabezar el
            documento con su nombre sugiere que la venta es suya.

            La celda se queda vacía y no se borra para no descuadrar la tabla:
            la de la derecha depende de este 58 % para alinearse.
        --}}
        <td style="width:58%;"></td>
        <td class="der">
            <div class="rotulo">Comprobante de venta</div>
            <div class="numero">{{ $f->invoice_number }}</div>
            <div class="tenue micro">
                {{ optional($f->invoice_date)->format('d/m/Y H:i') }}
                · Pedido #{{ $f->orderSales_id }}
            </div>
        </td>
    </tr>
</table>

<table class="partes">
    <tr>
        <td>
            <div class="rotulo">Vendido por</div>
            <div><strong>{{ $negocio['nombre'] ?? '—' }}</strong></div>
            @if (!empty($negocio['razon_social']))
                <div class="tenue micro">{{ $negocio['razon_social'] }}</div>
            @endif
            @if (!empty($negocio['nit']))
                <div class="tenue micro">NIT {{ $negocio['nit'] }}</div>
            @endif
            @if (!empty($negocio['direccion']))
                <div class="tenue micro">{{ $negocio['direccion'] }}</div>
            @endif
        </td>
        <td>
            {{-- "Vendido a" y no "Entregado a": lo que constata este
                 documento es una compra, no un trayecto. --}}
            <div class="rotulo">Vendido a</div>
            <div><strong>{{ $comprador['nombre'] ?? '—' }}</strong></div>
            @if (!empty($comprador['telefono']))
                <div class="tenue micro">{{ $comprador['telefono'] }}</div>
            @endif
            @if (!empty($comprador['entrega']))
                <div class="tenue micro">{{ $comprador['entrega'] }}</div>
            @endif
        </td>
    </tr>
</table>

<div class="tabla"><table>
    <thead>
        <tr>
            <th>Producto</th>
            {{-- Anchos en px de CSS: la hoja mide 528 px de ancho (5,5 pulgadas
                 a 96 ppp) y con los márgenes quedan 484 útiles. Con la letra en
                 11 px, "$ 199.817" no cabía en las columnas de antes. --}}
            <th class="der" style="width:46px;">Cant.</th>
            <th class="der" style="width:86px;">Precio</th>
            <th class="der" style="width:95px;">Importe</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($renglones as $r)
            <tr>
                <td>{{ $r['producto'] }}</td>
                {{-- Lo pesado con su medida: «0,52 kg», «1 litro»; lo que se cuenta, el número. --}}
                <td class="der">{{ ($r['unidad'] ?? 'unidad') === 'unidad' ? $r['cantidad'] : \App\Support\UnidadDeVenta::enPalabras((float) $r['cantidad'], $r['unidad']) }}</td>
                <td class="der">{{ $pesos($r['precio_unit']) }}</td>
                <td class="der">{{ $pesos($r['importe']) }}</td>
            </tr>
        @empty
            {{-- Puede pasar con pedidos viejos cuyo detalle nunca se guardó: se
                 dice, en vez de dejar la tabla en blanco como si no se hubiera
                 vendido nada. --}}
            <tr>
                <td colspan="4" class="tenue">
                    Este pedido no tiene renglones registrados.
                </td>
            </tr>
        @endforelse
    </tbody>
</table></div>

<table class="totales">
    <tr>
        <td style="width:62%;" class="tenue micro">
            @if (!empty($entrega['medio_pago']))
                Pago: {{ $entrega['medio_pago'] }}
                @if ($f->payment_reference) · Ref. {{ $f->payment_reference }} @endif
                <br>
            @endif
            @if (!empty($entrega['domiciliario']))
                Entregado por {{ $entrega['domiciliario'] }}
            @endif
        </td>
        <td>
            <table>
                <tr>
                    <td class="tenue">Subtotal</td>
                    <td class="der">{{ $pesos($f->subtotal) }}</td>
                </tr>
                @if ((float) $f->descuento > 0)
                    <tr>
                        <td class="tenue">Descuento</td>
                        <td class="der">− {{ $pesos($f->descuento) }}</td>
                    </tr>
                @endif
                @if ((float) $f->domicilio > 0)
                    <tr>
                        <td class="tenue">Domicilio</td>
                        <td class="der">{{ $pesos($f->domicilio) }}</td>
                    </tr>
                @endif
                <tr class="total-final">
                    <td>Total</td>
                    <td class="der">{{ $pesos($f->total) }}</td>
                </tr>
            </table>
        </td>
    </tr>
</table>

@if ($f->estaAnulada())
    {{-- Se conserva el número y el contenido: un hueco en el consecutivo es
         justo lo que un comprobante no puede tener. Lo que cambia es que el
         documento dice, sin lugar a dudas, que no vale. --}}
    <div class="anulada">
        ANULADA el {{ optional($f->voided_at)->format('d/m/Y H:i') }}
        @if ($f->void_reason) — {{ $f->void_reason }} @endif
    </div>
@endif

<x-pdf.aviso tono="saber" titulo="Comprobante interno de la operación">
    <strong>No es una factura electrónica</strong>
    y no reemplaza la facturación ante la DIAN.
    <br>
    Los valores son los que se cobraron al entregar el pedido y no cambian
    después.
</x-pdf.aviso>

</body>
</html>
