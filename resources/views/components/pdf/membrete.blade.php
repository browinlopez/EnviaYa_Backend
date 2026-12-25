@props(['titulo', 'detalle' => null])
<div class="membrete">
    <table><tr>
        <td><img src="{{ \App\Support\PdfDeMarca::marca('logo-texto.png') }}" alt="VeciPa'Ya"></td>
        <td class="doc">{{ $titulo }}@if ($detalle)<span>{{ $detalle }}</span>@endif</td>
    </tr></table>
</div>
