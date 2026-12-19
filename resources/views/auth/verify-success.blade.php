@extends('auth.partials.marco')

@section('titulo', 'Correo confirmado')

@section('figura', 'domiciliario-pulgar-arriba.png')

@section('contenido')
 <span class="etiqueta">Cuenta activa</span>
 <h1>¡Listo, correo confirmado!</h1>

 @if ($enElCelular ?? false)
  <p>Vuelve a <strong>VeciPa’Ya</strong>: la app ya te dejó adentro, sin volver a escribir la contraseña.</p>
  <a href="{{ $irA }}" class="boton" id="abrir-la-app">Abrir VeciPa’Ya</a>
  <p class="nota">Si la app no se abre sola, ábrela tú desde el teléfono. Si te registraste en otro teléfono, allá ya entraste.</p>
 @else
  <p>Tu cuenta quedó activa. Si te registraste desde el celular, <strong>la app ya te dejó adentro</strong>: vuelve a ella y empieza a pedir.</p>
  <a href="{{ $irA ?? config('services.sitio.url') }}" class="boton">Ir a VeciPa’Ya</a>
 @endif
@endsection

@if ($enElCelular ?? false)
 @push('scripts')
  {{-- En el teléfono se intenta volver a la app sola; si no está instalada, el botón sigue ahí. --}}
  <script>setTimeout(function () { window.location.href = document.getElementById('abrir-la-app').href; }, 900);</script>
 @endpush
@endif
