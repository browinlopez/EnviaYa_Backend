{{-- Marco de los correos de cuenta (verificar, contraseña): diseño propio con la paleta oficial, no la plantilla de Laravel. --}}
@php
 $sitio = rtrim((string) config('services.sitio.url'), '/');
 $medios = rtrim((string) config('filesystems.disks.r2.url'), '/').'/marca/correo';
 $letra = "'Nunito', 'Segoe UI', Roboto, Helvetica, Arial, sans-serif";
@endphp
<!DOCTYPE html>
<html lang="es" xml:lang="es" xmlns="http://www.w3.org/1999/xhtml">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta http-equiv="Content-Language" content="es">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title>@yield('titulo') | VeciPa’Ya</title>
<link href="https://fonts.googleapis.com/css2?family=Nunito:wght@600;800;900&display=swap" rel="stylesheet">
<style>
 @media only screen and (max-width: 620px) {
  .caja { width: 100% !important; }
  .col { display: block !important; width: 100% !important; box-sizing: border-box !important; text-align: center !important; }
  .col-texto { padding: 30px 24px 8px !important; }
  .col-figura img { width: 190px !important; margin: 0 auto !important; }
  .titulo { font-size: 27px !important; }
  .pad { padding-left: 24px !important; padding-right: 24px !important; }
  .boton-celda { margin: 0 auto !important; }
 }
</style>
</head>
<body lang="es" style="margin:0;padding:0;background-color:#F7F8FC;">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;">@yield('previa')</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#F7F8FC;">
<tr><td align="center" style="padding:28px 12px 36px;">
<table role="presentation" class="caja" width="600" cellpadding="0" cellspacing="0" style="width:600px;">

 <tr><td style="padding:0 6px 18px;">
  <a href="{{ $sitio }}"><img src="{{ $sitio }}/logotipo.png" alt="VeciPa’Ya" height="34" style="height:34px;width:auto;border:0;display:block;"></a>
 </td></tr>

 {{-- Portada índigo: el titular a la izquierda y el personaje a la derecha, que salta a abajo en el teléfono. --}}
 <tr><td style="background-color:#1B1464;border-radius:26px;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr>
   <td class="col col-texto" valign="middle" width="62%" style="padding:40px 10px 40px 40px;font-family:{!! $letra !!};">
    <p style="margin:0 0 12px;font-size:12px;font-weight:800;letter-spacing:.14em;text-transform:uppercase;color:#F59E0B;">@yield('antetitulo')</p>
    <h1 class="titulo" style="margin:0 0 14px;font-size:31px;line-height:1.15;font-weight:900;color:#FFFFFF;">@yield('titular')</h1>
    <p style="margin:0 0 26px;font-size:16px;line-height:1.55;color:#C9C5F0;">@yield('bajada')</p>
    <table role="presentation" class="boton-celda" cellpadding="0" cellspacing="0"><tr>
     <td style="background-color:#F59E0B;border-radius:14px;">
      <a href="@yield('enlace')" target="_blank" rel="noopener" style="display:inline-block;padding:15px 30px;font-family:{!! $letra !!};font-size:16px;font-weight:900;color:#1B1464;text-decoration:none;">@yield('boton') &rarr;</a>
     </td>
    </tr></table>
   </td>
   <td class="col col-figura" valign="bottom" width="38%" align="right" style="padding:24px 20px 0 0;">
    <img src="{{ $medios }}/@yield('figura')" alt="" width="210" style="width:210px;height:auto;border:0;display:block;">
   </td>
  </tr>
  </table>
 </td></tr>

 <tr><td style="height:14px;line-height:14px;font-size:0;">&nbsp;</td></tr>

 @yield('debajo')

 <tr><td class="pad" style="padding:26px 30px 0;font-family:{!! $letra !!};">
  <p style="margin:0 0 10px;font-size:13px;line-height:1.6;color:#5B5E6B;">@yield('letra_menuda')</p>
  <p style="margin:0;font-size:12px;line-height:1.6;color:#6B6E7C;">Si el botón no funciona, copia esta dirección en tu navegador:<br>
   <a href="@yield('enlace')" style="color:#5F5A92;word-break:break-all;">@yield('enlace')</a></p>
 </td></tr>

 <tr><td class="pad" style="padding:30px 30px 0;font-family:{!! $letra !!};border-top:0;">
  <p style="margin:0;font-size:12px;line-height:1.7;color:#6B6E7C;">
   <strong style="color:#1B1464;">VeciPa’Ya</strong> · Las tiendas de tu barrio, a domicilio.<br>
   <a href="{{ $sitio }}" style="color:#6B6E7C;">vecipaya.com</a> · <a href="mailto:{{ config('services.sitio.correo_soporte') }}" style="color:#6B6E7C;">Soporte</a><br>
   © {{ date('Y') }} VeciPa’Ya. Todos los derechos reservados.
  </p>
 </td></tr>

</table>
</td></tr>
</table>
</body>
</html>
