{{-- Plantilla de TODAS las notificaciones por correo que no traen la suya (hoy, los avisos de respaldo de spatie).
     Antes llevaba el texto de «verifica tu cuenta» y cada aviso de respaldo llegaba como un correo de bienvenida. --}}
<x-mail::message>
<div style="text-align:center;margin-bottom:20px;">
<img src="{{ rtrim(config('services.sitio.url'), '/') }}/logotipo.png" width="120" alt="VeciPa’Ya">
</div>

@if (! empty($greeting))
# {{ $greeting }}
@elseif ($level === 'error')
# Hay un problema
@endif

@foreach ($introLines as $line)
{{ $line }}

@endforeach

@isset($actionText)
<x-mail::button :url="$actionUrl" :color="$level === 'error' ? 'error' : 'primary'">
{{ $actionText }}
</x-mail::button>
@endisset

@foreach ($outroLines as $line)
{{ $line }}

@endforeach

@if (! empty($salutation))
{{ $salutation }}
@else
**Equipo VeciPa’Ya**
@endif

@isset($actionText)
<x-slot:subcopy>
Si el botón «{{ $actionText }}» no funciona, copia esta dirección en el navegador: <span class="break-all">[{{ $displayableActionUrl }}]({{ $actionUrl }})</span>
</x-slot:subcopy>
@endisset
</x-mail::message>
