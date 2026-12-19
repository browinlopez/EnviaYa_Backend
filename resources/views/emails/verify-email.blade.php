{{-- El primer correo de cada vecino y sin él no puede entrar. Sin emojis: lectores de pantalla y antispam. --}}
@extends('emails.marco')

@php($primerNombre = trim((string) \Illuminate\Support\Str::of($nombre ?? '')->before(' ')))

@section('titulo', 'Confirma tu correo')
@section('previa', 'Un toque y la app te deja adentro, sin volver a escribir la contraseña.')
@section('antetitulo', 'Bienvenido al barrio')
@section('titular'){{ $primerNombre !== '' ? $primerNombre.', tu' : 'Tu' }} barrio ya te está esperando.@endsection
@section('bajada', 'Confirma tu correo y la app te deja adentro sola, sin volver a escribir la contraseña.')
@section('enlace', $actionUrl)
@section('boton', 'Confirmar mi correo')
@section('figura', 'vecino-con-mercado.png')

@section('debajo')
 <tr><td style="background-color:#FFFFFF;border-radius:26px;padding:30px 30px 26px;" class="pad">
  <img src="{{ rtrim((string) config('filesystems.disks.r2.url'), '/') }}/marca/correo/tira-del-barrio.png" alt="" width="540" style="width:100%;max-width:540px;height:auto;border:0;display:block;margin:0 auto 18px;">
  <p style="margin:0;font-family:'Nunito','Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:17px;line-height:1.5;font-weight:800;color:#1F2933;text-align:center;">
   La tienda, la droguería y el restaurante de siempre, a un toque de tu apartamento.
  </p>
 </td></tr>
 <tr><td style="height:14px;line-height:14px;font-size:0;">&nbsp;</td></tr>
@endsection

@section('letra_menuda')El enlace dura <strong>una hora</strong>; si se te pasa, en la app toca «No me llegó, reenviar». ¿No creaste esta cuenta? Ignora este correo: sin confirmar, no se activa.@endsection
