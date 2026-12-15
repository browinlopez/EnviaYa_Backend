{{-- La de Breeze salía con el logo de Laravel y en inglés; esta sigue a «¡Correo verificado!». --}}
<!DOCTYPE html>
<html lang="es">
<head>
 <meta charset="UTF-8">
 <title>Crea tu contraseña nueva | VeciPa’Ya</title>
 <meta name="viewport" content="width=device-width, initial-scale=1">
 @include('auth.partials.estilo-de-la-cuenta')
</head>
<body>

 <main class="container">
 <div class="logo">
 <img src="{{ rtrim(config('services.sitio.url'), '/') }}/logotipo.png" alt="VeciPa’Ya">
 </div>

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

 <button type="submit" class="button">Guardar contraseña</button>
 </form>

 <div class="footer">
 © {{ date('Y') }} VeciPa’Ya. Todos los derechos reservados.
 </div>
 </main>

</body>
</html>
