@props(['capitulos' => [], 'paginas' => []])
<div class="indice">
    <h1>Contenido</h1>
    <table>
        @foreach (array_values($capitulos) as $i => $titulo)
            <tr>
                <td class="num"><span>{{ $i + 1 }}</span></td>
                <td>{{ $titulo }}</td>
                <td class="pag">{{ $paginas['c'.($i + 1)] ?? '' }}</td>
            </tr>
        @endforeach
    </table>
</div>
<div class="salto"></div>
