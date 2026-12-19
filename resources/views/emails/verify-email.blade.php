{{-- El primer correo que recibe cada vecino, y sin él no puede entrar. Sin emojis: lectores de pantalla y antispam. --}}
@component('mail::message')
<span class="etiqueta">Falta un paso</span>

# ¡Hola{{ isset($nombre) && $nombre !== '' ? ', '.e(\Illuminate\Support\Str::of($nombre)->before(' ')) : '' }}! Confirma tu correo

Gracias por unirte a VeciPa’Ya. Con un toque activas tu cuenta y la app te deja adentro sola, sin volver a escribir la contraseña.

<table class="pasos" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td valign="top" width="26"><div class="paso-numero paso-numero-hecho">1</div></td>
<td class="paso-texto"><strong>Creaste tu cuenta.</strong> Listo.</td>
</tr>
<tr>
<td valign="top" width="26"><div class="paso-numero paso-numero-ahora">2</div></td>
<td class="paso-texto"><strong>Confirma tu correo</strong> con el botón de abajo.</td>
</tr>
<tr>
<td valign="top" width="26"><div class="paso-numero">3</div></td>
<td class="paso-texto"><strong>Pide en tu conjunto</strong> a los negocios del barrio.</td>
</tr>
</table>

@component('mail::button', ['url' => $actionUrl])
Confirmar mi correo
@endcomponent

@component('mail::panel')
El enlace dura **una hora**. Si se te pasa, pide otro desde la app con «No me llegó, reenviar».
@endcomponent

Si no creaste esta cuenta, ignora este correo: sin confirmar, no se activa.

@slot('subcopy')
Si el botón no funciona, copia esta dirección en tu navegador:<br>
<span class="enlace-largo">{{ $actionUrl }}</span>
@endslot
@endcomponent
