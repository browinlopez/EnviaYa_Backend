@props(['etiqueta', 'titulo', 'bajada' => null, 'fecha', 'para' => "Equipo de VeciPa'Ya", 'publico' => 'Uso interno', 'personajes' => ['el-tablero', 'equipo-todo-al-dia']])
@php
    use App\Support\PdfDeMarca;
    $largo = mb_strlen($titulo) > 34;
@endphp
<div class="portada-hoja"><div class="portada">
    <img class="fondo" src="{{ PdfDeMarca::marca('portada-fondo.jpg') }}" alt="">
    <img class="logo" src="{{ PdfDeMarca::marca('logo-texto-blanco.png') }}" alt="VeciPa'Ya">
    <div class="texto">
        <span class="etiqueta">{{ $etiqueta }}</span>
        <h1 class="{{ $largo ? 'largo' : '' }}">{{ $titulo }}</h1>
        @if ($bajada)<p class="bajada">{{ $bajada }}</p>@endif
    </div>
    <div class="personajes">
        @foreach (array_slice($personajes, 0, 2) as $i => $p)
            <img class="p{{ $i }}" src="{{ PdfDeMarca::marca("personajes/{$p}.png") }}" alt="">
        @endforeach
    </div>
    <div class="linea"></div>
    <table class="pie-portada"><tr>
        <td><b>Contenido del {{ $fecha }}</b><span>vecipaya.com</span></td>
        <td class="der"><b>{{ $para }}</b><span>{{ $publico }}</span></td>
    </tr></table>
</div></div>
<div class="salto"></div>
<style>
    .portada-hoja { position: relative; height: 680pt; }
    .portada { position: absolute; top: -44pt; left: -54pt; width: 612pt; height: 792pt; color: #ffffff; }
    .portada .fondo { position: absolute; top: 0; left: 0; width: 612pt; height: 792pt; }
    .portada .logo { position: absolute; top: 70pt; left: 64pt; width: 160pt; }
    .portada .texto { position: absolute; top: 182pt; left: 58pt; width: 400pt; }
    .portada .etiqueta { display: inline-block; border: 1px solid #6e66c0; background: #3b3392; color: #ffe08a; font-size: 10pt; font-weight: 600; border-radius: 13pt; padding: 5pt 13pt; }
    .portada h1 { color: #ffffff; font-size: 36pt; font-weight: 800; letter-spacing: -0.8pt; line-height: 1.08; margin: 20pt 0 10pt; }
    .portada h1.largo { font-size: 30pt; }
    .portada .bajada { color: #dcd8f7; font-size: 12pt; line-height: 1.45; }
    .portada .personajes { position: absolute; top: 486pt; left: 120pt; width: 446pt; height: 204pt; text-align: right; white-space: nowrap; }
    .portada .personajes img { height: 200pt; margin-left: 2pt; }
    .portada .linea { position: absolute; top: 688pt; left: 58pt; width: 496pt; border-top: 1px solid #6e66c0; }
    .portada .pie-portada { position: absolute; top: 700pt; left: 58pt; width: 496pt; border-collapse: collapse; }
    .portada .pie-portada td { color: #ffffff; padding: 0; border: 0; font-size: 10.4pt; }
    .portada .pie-portada b { display: block; font-weight: bold; }
    .portada .pie-portada span { display: block; color: #c9c3f0; font-size: 9.4pt; margin-top: 2pt; }
    .portada .pie-portada .der { text-align: right; }
</style>
