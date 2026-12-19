{{-- Marco de las páginas de cuenta: banda índigo con el logotipo blanco, tarjeta y pie. --}}
<!DOCTYPE html>
<html lang="es">
<head>
 <meta charset="UTF-8">
 <title>@yield('titulo') | VeciPa’Ya</title>
 <meta name="viewport" content="width=device-width, initial-scale=1">
 <meta name="theme-color" content="#1b1464">
 <link href="https://fonts.googleapis.com/css2?family=Nunito:wght@600;700;800;900&display=swap" rel="stylesheet">
 <link rel="icon" href="{{ rtrim(config('services.sitio.url'), '/') }}/favicon.png">
 @include('auth.partials.estilo-de-la-cuenta')
</head>
<body>
 <main class="tarjeta">
  <div class="banda">
   <img class="logo" src="{{ rtrim(config('services.sitio.url'), '/') }}/logotipo-blanco.png" alt="VeciPa’Ya">
   @hasSection('figura')
    <img class="figura" src="{{ rtrim((string) config('filesystems.disks.r2.url'), '/') }}/marca/correo/@yield('figura')" alt="">
   @endif
  </div>
  <div class="cuerpo">
   @yield('contenido')
  </div>
 </main>
 <footer class="pie">
  © {{ date('Y') }} VeciPa’Ya · <a href="{{ config('services.sitio.url') }}">vecipaya.com</a>
  · <a href="mailto:{{ config('services.sitio.correo_soporte') }}">Soporte</a>
 </footer>
 @stack('scripts')
</body>
</html>
