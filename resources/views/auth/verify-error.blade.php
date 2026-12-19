@extends('auth.partials.marco')

@section('titulo', 'No pudimos confirmar tu correo')

@section('contenido')
 <div class="icono icono-error" aria-hidden="true"><span>
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round"><path d="M7 7l10 10M17 7L7 17"/></svg>
 </span></div>

 <span class="etiqueta">{{ ($caducado ?? false) ? 'Enlace vencido' : 'Enlace sin validez' }}</span>
 <h1>{{ ($caducado ?? false) ? 'Este enlace ya venció' : 'No pudimos confirmar tu correo' }}</h1>

 <p>{{ $message ?? 'El enlace de verificación no es válido o ya venció.' }}</p>

 {{-- Pedir otro enlace aquí mismo, sin tener que volver a la app. --}}
 <form method="POST" action="{{ route('verify.email.reenviar') }}">
  @csrf
  <label for="email">Escribe tu correo y te mandamos uno nuevo</label>
  <input id="email" name="email" type="email" required autocomplete="email"
   placeholder="tucorreo@ejemplo.com" value="{{ old('email', $email ?? '') }}">
  @foreach ($errors->get('email') as $mensaje)
   <p class="error" role="alert">{{ $mensaje }}</p>
  @endforeach
  <button type="submit" class="boton">Enviarme un enlace nuevo</button>
 </form>

 <a href="mailto:{{ config('services.sitio.correo_soporte') }}" class="secundario">¿Sigue sin funcionar? Escríbenos</a>
@endsection
