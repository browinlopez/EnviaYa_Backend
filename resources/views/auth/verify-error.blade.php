@extends('auth.partials.marco')

@section('titulo', 'No pudimos confirmar tu correo')

@section('figura', 'domiciliario-pensando.png')

@section('contenido')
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
