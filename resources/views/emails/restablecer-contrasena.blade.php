{{-- Sin emojis, como el de verificación: lectores de pantalla y filtros antispam. --}}
@extends('emails.marco')

@section('titulo', 'Crea tu contraseña nueva')
@section('previa', 'Pediste cambiar la contraseña de tu cuenta en VeciPa’Ya.')
@section('antetitulo', 'Cambio de contraseña')
@section('titular', 'Crea tu contraseña nueva.')
@section('bajada', 'Pediste cambiar la contraseña de tu cuenta. Toca el botón y escríbela dos veces.')
@section('enlace', $url)
@section('boton', 'Crear contraseña nueva')
@section('figura', 'celador-con-llaves.png')
@section('debajo')
 <tr><td style="height:4px;line-height:4px;font-size:0;">&nbsp;</td></tr>
@endsection
@section('letra_menuda')El enlace dura <strong>{{ $minutos }} minutos</strong>. ¿No pediste este cambio? Ignora este correo: tu contraseña sigue igual.@endsection
