{{-- Quien llega desde el celular no tiene nada que hacer en el login del panel: vuelve a la app. --}}
<!DOCTYPE html>
<html lang="es">
<head>
 <meta charset="UTF-8">
 <title>Contraseña cambiada | VeciPa’Ya</title>
 <meta name="viewport" content="width=device-width, initial-scale=1">
 @include('auth.partials.estilo-de-la-cuenta')
</head>
<body>

 <main class="container">
 <div class="logo">
 <img src="{{ rtrim(config('services.sitio.url'), '/') }}/logotipo.png" alt="VeciPa’Ya">
 </div>

 <div class="success-icon" aria-hidden="true"></div>

 <h1>¡Contraseña cambiada!</h1>

 <p>Tu contraseña nueva quedó guardada.<br>
 Vuelve a la aplicación <strong>VeciPa’Ya</strong> y entra con ella.</p>

 <div class="footer">
 © {{ date('Y') }} VeciPa’Ya. Todos los derechos reservados.
 </div>
 </main>

</body>
</html>
