{{-- Sin emojis, como el de verificación: lectores de pantalla y filtros antispam. --}}
@component('mail::message')
# Restablece tu contraseña

Recibimos una solicitud para cambiar la contraseña de tu cuenta en VeciPa’Ya.
Pulsa el botón para crear una nueva:

@component('mail::button', ['url' => $url])
Crear contraseña nueva
@endcomponent

Si el botón no funciona, copia esta dirección en tu navegador:

<small style="word-break: break-all; color: #6b7280;">{{ $url }}</small>

El enlace caduca en {{ $minutos }} minutos. Si se te pasa, pide otro desde la aplicación.

---

Si no pediste este cambio, ignora este correo: tu contraseña sigue igual.

Equipo VeciPa’Ya
@endcomponent
