<?php

declare(strict_types=1);

namespace App\Support;

use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\FontMetrics;
use Dompdf\Frame;
use Dompdf\Options;

// Los PDFs con el diseño de los informes: letra Plus Jakarta, pie con página e índice numerado.
final class PdfDeMarca
{
    public const LETRA = 'Jakarta';

    private const PESOS = ['normal' => 'Regular', '600' => 'SemiBold', 'bold' => 'Bold', '800' => 'ExtraBold'];

    /**
     * @param  callable(array<string,int>): string  $html  recibe la página de cada capítulo y devuelve el documento
     * @param  array|string  $papel  'letter' o un tamaño en puntos
     * @param  ?string  $pie  texto de la izquierda del pie; sin él, el pie solo lleva la página
     * @param  bool  $conPortada  la primera hoja no lleva pie ni cuenta en la numeración
     */
    public static function generar(callable $html, array|string $papel = 'letter', ?string $pie = null, bool $conPortada = false, bool $numerar = true): string
    {
        $paginas = [];
        $primero = self::armar($html([]), $papel, $paginas);

        // Con capítulos, una segunda pasada pone en el índice la página donde cayó cada uno.
        $dompdf = $paginas === [] ? $primero : self::armar($html(self::corridas($paginas, $conPortada)), $papel);

        if ($numerar) {
            self::pie($dompdf, $pie, $conPortada);
        }

        return (string) $dompdf->output();
    }

    /** Las opciones de siempre: sin red y con la carpeta de la marca a la vista. */
    public static function opciones(): Options
    {
        $fuentes = storage_path('framework/cache/dompdf');
        if (! is_dir($fuentes)) {
            @mkdir($fuentes, 0775, true);
        }

        $opciones = new Options;
        $opciones->set('defaultFont', self::LETRA);
        $opciones->set('isRemoteEnabled', false);
        $opciones->set('isHtml5ParserEnabled', true);
        $opciones->set('fontDir', $fuentes);
        $opciones->set('fontCache', $fuentes);
        $opciones->set('chroot', [resource_path(), base_path('vendor/dompdf/dompdf')]);

        return $opciones;
    }

    /** Una imagen de `resources/marca` como ruta que dompdf puede leer. */
    public static function marca(string $archivo): string
    {
        return str_replace('\\', '/', resource_path('marca/'.$archivo));
    }

    /** @param  array<string,int>  $paginas */
    private static function armar(string $html, array|string $papel, ?array &$paginas = null): Dompdf
    {
        $dompdf = new Dompdf(self::opciones());
        self::letras($dompdf->getFontMetrics());

        if ($paginas !== null) {
            $dompdf->setCallbacks([[
                'event' => 'end_frame',
                'f' => function (Frame $marco, Canvas $lienzo) use (&$paginas) {
                    $nodo = $marco->get_node();
                    if ($nodo instanceof \DOMElement && $nodo->hasAttribute('data-capitulo')) {
                        $paginas[$nodo->getAttribute('data-capitulo')] ??= $lienzo->get_page_number();
                    }
                },
            ]]);
        }

        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper($papel, 'portrait');
        $dompdf->render();

        return $dompdf;
    }

    /** Registra Plus Jakarta una vez por servidor; si falla, dompdf cae a su letra por defecto. */
    private static function letras(FontMetrics $metricas): void
    {
        if (isset($metricas->getFontFamilies()[mb_strtolower(self::LETRA)]['800'])) {
            return;
        }
        foreach (self::PESOS as $peso => $archivo) {
            $metricas->registerFont(
                ['family' => self::LETRA, 'weight' => $peso, 'style' => 'normal'],
                str_replace('\\', '/', resource_path("fonts/plus-jakarta/PlusJakartaSans-{$archivo}.ttf")),
            );
        }
    }

    /** @param  array<string,int>  $paginas */
    private static function corridas(array $paginas, bool $conPortada): array
    {
        return array_map(fn (int $p) => $conPortada ? $p - 1 : $p, $paginas);
    }

    private static function pie(Dompdf $dompdf, ?string $texto, bool $conPortada): void
    {
        $lienzo = $dompdf->getCanvas();
        $metricas = $dompdf->getFontMetrics();
        $normal = $metricas->getFont(self::LETRA) ?? $metricas->getFont('DejaVu Sans');
        $negrita = $metricas->getFont(self::LETRA, 'bold') ?? $normal;
        $ancho = $lienzo->get_width();
        $alto = $lienzo->get_height();
        $margen = $ancho > 500 ? 54 : 28;

        $lienzo->page_script(function (int $pagina, int $total, Canvas $lienzo, FontMetrics $metricas) use ($texto, $conPortada, $normal, $negrita, $ancho, $alto, $margen) {
            if ($conPortada && $pagina === 1) {
                return;
            }
            $n = $conPortada ? $pagina - 1 : $pagina;
            $de = $conPortada ? $total - 1 : $total;
            $y = $alto - 34;
            if ($texto !== null) {
                $lienzo->text($margen, $y, $texto, $normal, 7, [0.42, 0.42, 0.5]);
            }
            $rotulo = "Página {$n} de {$de}";
            $lienzo->text($ancho - $margen - $metricas->getTextWidth($rotulo, $negrita, 7), $y, $rotulo, $negrita, 7, [0.106, 0.078, 0.392]);
        });
    }
}
