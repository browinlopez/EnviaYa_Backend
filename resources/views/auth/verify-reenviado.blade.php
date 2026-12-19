@extends('auth.partials.marco')

@section('titulo', 'Revisa tu correo')

@section('contenido')
 <div class="icono icono-correo" aria-hidden="true"><span>
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="M4 7l8 6 8-6"/></svg>
 </span></div>

 <span class="etiqueta">Enlace enviado</span>
 <h1>Revisa tu correo</h1>

 {{-- Mismo texto exista o no la cuenta: no se confirma quién está registrado. --}}
 <p>Si <strong>{{ $email }}</strong> tiene una cuenta por confirmar, te mandamos un enlace nuevo.</p>

 <p class="nota">Abre el correo <strong>más reciente</strong> de VeciPa’Ya y pulsa «Confirmar mi correo». El enlace dura una hora. Si no lo ves, mira en spam o en promociones.</p>

 <a href="{{ config('services.sitio.url') }}" class="secundario">Volver a VeciPa’Ya</a>
@endsection
