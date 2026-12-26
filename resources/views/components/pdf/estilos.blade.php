@props(['margen' => '44pt 54pt 60pt 54pt'])
{{-- Los estilos de los PDFs de VeciPa'Ya: los mismos colores y formas de los manuales, sin bordes de color a la izquierda. --}}
<style>
    @page { margin: {{ $margen }}; }
    * { box-sizing: border-box; }
    body { font-family: 'Jakarta', 'DejaVu Sans', sans-serif; font-size: 9.6pt; color: #1f2933; line-height: 1.45; margin: 0; }
    p { margin: 0 0 6pt; }
    b, strong { font-weight: bold; }
    h1, h2, h3 { color: #1b1464; font-weight: bold; margin: 0; line-height: 1.15; }
    h3 { font-size: 11pt; margin: 14pt 0 6pt; }
    .salto { page-break-before: always; }
    .junto { page-break-inside: avoid; }
    .gris { color: #6b6f7e; }
    .sube { color: #0f7234; } .baja { color: #b42318; }
    .nota { color: #575e6b; font-size: 8.6pt; margin: 6pt 0 0; }
    ul.puntos { margin: 4pt 0 8pt; padding: 0 0 0 12pt; }
    ul.puntos li { margin: 0 0 4pt; }

    .cap { border: 1px solid #d7d4f0; border-radius: 14pt; background: #f4f3fd; padding: 16pt 20pt; margin: 0 0 14pt; }
    .cap table { width: 100%; border-collapse: collapse; }
    .cap td { vertical-align: middle; padding: 0; border: 0; }
    .cap .num { font-size: 7.6pt; font-weight: bold; letter-spacing: 1.4pt; color: #6c5ce7; text-transform: uppercase; margin-bottom: 4pt; }
    .cap h2 { font-size: 21pt; letter-spacing: -0.3pt; }
    .cap .bajada { color: #3a4454; font-size: 9.4pt; margin-top: 5pt; }
    .cap .pers { width: 86pt; text-align: right; }
    .cap .pers img { height: 74pt; }

    .tabla { border: 1px solid #e4e7ec; border-radius: 10pt; margin: 0 0 10pt; }
    .tabla table { width: 100%; border-collapse: collapse; }
    .tabla th { background: #f1f3f9; color: #1b1464; font-size: 7.4pt; font-weight: bold; text-transform: uppercase; letter-spacing: 0.4pt; text-align: left; padding: 8pt 9pt; vertical-align: middle; }
    .tabla th:first-child { border-top-left-radius: 9pt; }
    .tabla th:last-child { border-top-right-radius: 9pt; }
    .tabla td { border-top: 1px solid #e4e7ec; padding: 6.5pt 9pt; vertical-align: top; }
    .tabla td:first-child { font-weight: 600; }
    .tabla tr.total td { font-weight: bold; }
    .tabla td.n, .tabla th.n, .tabla td.der, .tabla th.der { text-align: right; }

    .kpis { width: 100%; border-collapse: collapse; margin: 0 0 10pt; }
    .kpis td { padding: 0 3pt; vertical-align: top; width: 25%; border: 0; }
    .kpis td:first-child { padding-left: 0; }
    .kpis td:last-child { padding-right: 0; }
    .kpi { border: 1px solid #e4e7ec; border-radius: 10pt; padding: 9pt 11pt; background: #ffffff; }
    .kpis small { display: block; color: #575e6b; font-size: 7.8pt; }
    .kpis b { display: block; font-size: 14pt; color: #1b1464; margin: 2pt 0; }
    .kpis span { font-size: 7.6pt; }

    .aviso { border-radius: 12pt; padding: 12pt 14pt; margin: 0 0 12pt; border: 1px solid #d7d4f0; background: #efeefc; }
    .aviso table { width: 100%; border-collapse: collapse; }
    .aviso td { border: 0; padding: 0; vertical-align: top; }
    .aviso .ico { width: 36pt; }
    .aviso .ico div { width: 24pt; height: 24pt; background: #ffffff; border-radius: 7pt; text-align: center; padding-top: 5pt; }
    .aviso .ico img { width: 13pt; height: 13pt; }
    .aviso .insignia { display: inline-block; background: #1b1464; color: #ffffff; font-size: 6.8pt; font-weight: bold; letter-spacing: 1pt; text-transform: uppercase; border-radius: 8pt; padding: 2pt 8pt; }
    .aviso .titulo { font-weight: bold; font-size: 10pt; margin: 4pt 0 2pt; color: #1f2933; }
    .aviso .cuerpo { color: #3a4454; }
    .aviso ul.puntos { margin-bottom: 0; }
    .aviso.ojo { background: #fef1dd; border-color: #f6d49a; }
    .aviso.ojo .insignia { background: #f59e0b; color: #3b2300; }
    .aviso.consejo { background: #e0f5f4; border-color: #b7e3e1; }
    .aviso.consejo .insignia { background: #0e7c7b; }

    .indice h1 { font-size: 26pt; margin: 6pt 0 14pt; }
    .indice table { width: 100%; border-collapse: collapse; }
    .indice td { border-bottom: 1px dashed #d7d4f0; padding: 8pt 0; font-size: 10.6pt; }
    .indice .num { width: 30pt; }
    .indice .num span { display: inline-block; background: #efeefc; color: #1b1464; font-weight: bold; font-size: 8pt; border-radius: 6pt; padding: 3pt 0; width: 20pt; text-align: center; }
    .indice .pag { text-align: right; font-weight: bold; color: #1b1464; width: 30pt; }

    .membrete { position: fixed; top: -34pt; left: 0; right: 0; height: 26pt; border-bottom: 1px solid #d7d4f0; }
    .membrete table { width: 100%; border-collapse: collapse; }
    .membrete td { border: 0; padding: 0; vertical-align: middle; }
    .membrete img { height: 18pt; }
    .membrete .doc { text-align: right; color: #1b1464; font-weight: bold; font-size: 8.6pt; }
    .membrete .doc span { display: block; color: #6b6f7e; font-weight: normal; font-size: 7pt; }
</style>
