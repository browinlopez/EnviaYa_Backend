@props(['tono' => 'saber', 'titulo' => null, 'insignia' => null])
@php
    $iconos = [
        'saber' => '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/>',
        'ojo' => '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
        'consejo' => '<path d="M9 18h6"/><path d="M10 22h4"/><path d="M12 2a7 7 0 0 0-4 12.7c.6.5 1 1.3 1 2.1V17h6v-.2c0-.8.4-1.6 1-2.1A7 7 0 0 0 12 2z"/>',
    ];
    $color = ['saber' => '#6c5ce7', 'ojo' => '#d97706', 'consejo' => '#0e7c7b'][$tono] ?? '#6c5ce7';
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="'.$color.'" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'.($iconos[$tono] ?? $iconos['saber']).'</svg>';
    $rotulo = $insignia ?? ['saber' => 'Bueno saber', 'ojo' => 'Ojo', 'consejo' => 'Consejo'][$tono] ?? 'Bueno saber';
@endphp
<div class="aviso {{ $tono }} junto">
    <table><tr>
        <td class="ico"><div><img src="data:image/svg+xml;base64,{{ base64_encode($svg) }}" alt=""></div></td>
        <td>
            <span class="insignia">{{ $rotulo }}</span>
            @if ($titulo)<div class="titulo">{{ $titulo }}</div>@endif
            <div class="cuerpo">{{ $slot }}</div>
        </td>
    </tr></table>
</div>
