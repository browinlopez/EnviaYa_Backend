{{-- Sin emojis, como el de verificación: lectores de pantalla y filtros antispam. --}}
@component('mail::message')
<span class="etiqueta">Cambio de contraseña</span>

# Crea tu contraseña nueva

Recibimos una solicitud para cambiar la contraseña de tu cuenta en VeciPa’Ya. Pulsa el botón y escríbela dos veces.

@component('mail::button', ['url' => $url])
Crear contraseña nueva
@endcomponent

@component('mail::panel')
El enlace dura **{{ $minutos }} minutos**. Si se te pasa, pide otro desde la app con «Olvidé mi contraseña».
@endcomponent

Si no pediste este cambio, ignora este correo: tu contraseña sigue igual.

@slot('subcopy')
Si el botón no funciona, copia esta dirección en tu navegador:<br>
<span class="enlace-largo">{{ $url }}</span>
@endslot
@endcomponent
