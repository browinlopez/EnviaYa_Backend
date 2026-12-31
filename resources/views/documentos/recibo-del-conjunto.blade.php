{{-- Recibo de un pago al conjunto. No es factura electrónica: no lleva CUFE ni resolución de la DIAN. --}}
@php
    $fecha = fn ($f) => \Illuminate\Support\Carbon::parse($f)->locale('es')->isoFormat('D [de] MMMM [de] YYYY');
    $metodos = ['transferencia' => 'Transferencia', 'consignacion' => 'Consignación', 'efectivo' => 'Efectivo', 'otro' => 'Otro medio'];
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <x-pdf.estilos margen="26pt 28pt 24pt 28pt" />
    <style>
        .cabeza { width: 100%; border-collapse: collapse; }
        .cabeza td { vertical-align: top; padding: 0; }
        .rotulo { font-size: 7pt; text-transform: uppercase; letter-spacing: 0.8pt; color: #6c5ce7; font-weight: bold; }
        .numero { font-size: 14pt; font-weight: 800; color: #1b1464; }
        .valor { margin: 16pt 0; padding: 14pt; border: 1px solid #d7d4f0; border-radius: 12pt; background: #f4f3fd; text-align: center; }
        .valor b { font-size: 22pt; color: #1b1464; }
    </style>
</head>
<body>
<table class="cabeza"><tr>
    <td>
        <div class="rotulo">Recibido por</div>
        <b>{{ $conjunto->name }}</b>
        @if (! empty($conjunto->tax_id))<div class="gris">NIT {{ $conjunto->tax_id }}</div>@endif
        <div class="gris">{{ $conjunto->address }}</div>
    </td>
    <td style="text-align: right;">
        <div class="rotulo">Recibo de pago</div>
        <div class="numero">{{ $p->recibo() }}</div>
    </td>
</tr></table>
<div class="valor"><div class="rotulo">Valor</div><b>$ {{ number_format((float) $p->amount, 0, ',', '.') }}</b></div>
<div class="tabla"><table>
    <tr><td>Apartamento</td><td>Torre {{ $apto->code }}, apartamento {{ $apto->unit_code }}</td></tr>
    <tr><td>Fecha del pago</td><td>{{ $fecha($p->paid_on) }}</td></tr>
    <tr><td>Medio</td><td>{{ $metodos[$p->method] }}@if ($p->reference), referencia {{ $p->reference }}@endif</td></tr>
    <tr><td>Confirmado</td><td>{{ $fecha($p->decided_at) }}, por la administración del conjunto</td></tr>
</table></div>
<p class="nota">El conjunto recibió este pago en su propia cuenta. No es una factura electrónica.</p>
</body>
</html>
