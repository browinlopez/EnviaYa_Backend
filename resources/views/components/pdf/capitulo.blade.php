@props(['n', 'titulo', 'personaje' => null, 'bajada' => null, 'salto' => false])
@php $img = $personaje ? \App\Support\PdfDeMarca::marca("personajes/{$personaje}.png") : null; @endphp
<div class="cap junto{{ $salto ? ' salto' : '' }}" data-capitulo="c{{ $n }}">
    <table><tr>
        <td>
            <div class="num">Capítulo {{ $n }}</div>
            <h2>{{ $titulo }}</h2>
            @if ($bajada)<div class="bajada">{{ $bajada }}</div>@endif
        </td>
        @if ($img && is_file($img))<td class="pers"><img src="{{ $img }}" alt=""></td>@endif
    </tr></table>
</div>
