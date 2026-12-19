@extends('auth.partials.marco')

@section('titulo', 'Crea tu contraseña nueva')

@section('figura', 'celador-con-llaves.png')

@section('contenido')
 <span class="etiqueta">Cambio de contraseña</span>
 <h1>Crea tu contraseña nueva</h1>

 <p>Escríbela dos veces para confirmar que quedó bien.</p>

 <form method="POST" action="{{ route('password.store') }}" novalidate>
 @csrf
 <input type="hidden" name="token" value="{{ $request->route('token') }}">

 <label for="email">Correo electrónico</label>
 <input id="email" type="email" name="email" value="{{ old('email', $request->email) }}" required autocomplete="username">
 @foreach ($errors->get('email') as $mensaje)
 <p class="error" role="alert">{{ $mensaje }}</p>
 @endforeach

 <label for="password">Contraseña nueva</label>
 <input id="password" type="password" name="password" required autofocus autocomplete="new-password">
 @foreach ($errors->get('password') as $mensaje)
 <p class="error" role="alert">{{ $mensaje }}</p>
 @endforeach

 <label for="password_confirmation">Repite la contraseña nueva</label>
 <input id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">
 @foreach ($errors->get('password_confirmation') as $mensaje)
 <p class="error" role="alert">{{ $mensaje }}</p>
 @endforeach

 <button type="submit" class="boton">Guardar contraseña</button>
 </form>
@endsection
