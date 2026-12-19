@props(['url'])
{{-- La cabecera de todos los correos: banda índigo con el logotipo blanco y una línea coral debajo. --}}
<tr>
<td class="header" align="center">
<table class="banda" align="center" width="570" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td class="banda-celda" align="center">
<a href="{{ rtrim(config('services.sitio.url'), '/') }}" style="display: inline-block;">
<img src="{{ rtrim(config('services.sitio.url'), '/') }}/logotipo-blanco.png" class="logo" alt="VeciPa’Ya" height="48">
</a>
</td>
</tr>
<tr>
<td class="banda-acento">&nbsp;</td>
</tr>
</table>
</td>
</tr>
