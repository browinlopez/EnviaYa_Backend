@extends('auth.partials.marco')

@section('titulo', 'Revisa tu correo')

@section('figura', 'equipo-mirando-mensajes.png')

@section('contenido')
 <span class="etiqueta">Enlace enviado</span>
 <h1>Revisa tu correo</h1>

 {{-- Mismo texto exista o no la cuenta: no se confirma quién está registrado. --}}
 <p>Si <strong>{{ $email }}</strong> tiene una cuenta por confirmar, te mandamos un enlace nuevo.</p>

 <p class="nota">Abre el correo <strong>más reciente</strong> de VeciPa’Ya y pulsa «Confirmar mi correo». El enlace dura una hora. Si no lo ves, mira en spam o en promociones.</p>

 <a href="{{ config('services.sitio.url') }}" class="secundario">Volver a VeciPa’Ya</a>
@endsection
