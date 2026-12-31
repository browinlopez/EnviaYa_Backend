<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Conjunto\ComplexAssembly;
use Carbon\CarbonImmutable;
use RuntimeException;
use ZipArchive;

// El borrador del acta. Un .docx es un zip con XML: no hace falta otra librería.
final class ActaEnWord
{
    /** @param  array<string, mixed>  $d */
    public static function generar(array $d): string
    {
        /** @var ComplexAssembly $a */
        $a = $d['asamblea'];
        $q = $d['quorum'];
        $hora = fn ($x) => $x === null ? '____' : CarbonImmutable::instance($x)->setTimezone((string) config('app.timezone'))->locale('es')->isoFormat('D [de] MMMM [de] YYYY, h:mm a');
        $xml = self::p('BORRADOR. Revísalo y complétalo antes de firmarlo.', cursiva: true)
            .self::p('ACTA DE ASAMBLEA '.mb_strtoupper($a->kind), 32, true).self::p((string) $d['conjunto']->name, 26, true).self::p($a->title, 24, true)
            .self::titulo('Datos de la reunión').self::tabla([
                ['Citada para', $hora($a->starts_at)], ['Empezó', $hora($a->started_at)], ['Terminó', $hora($a->ended_at)],
                ['Modalidad', ucfirst($a->mode).($a->second_call ? ', segunda convocatoria' : '')], ['Lugar', $a->place ?? 'Virtual'],
            ])
            .self::titulo('Orden del día').implode('', array_map(self::p(...), preg_split('/\R/u', $a->agenda) ?: []))
            .self::titulo('Quórum').self::p("Al terminar estaban {$q['presentes']} de {$q['apartamentos']} apartamentos, que suman el ".self::porcentaje($q['porcentaje']).' de los coeficientes.')
            .self::p('Quórum pedido: '.($a->second_call ? 'los que lleguen, por ser segunda convocatoria.' : self::umbral($q['pide']).'.'))
            .self::titulo('Presidente y secretario').self::p('Presidente: ______________________________').self::p('Secretario: ______________________________')
            .self::titulo('Decisiones').($d['votaciones'] === [] ? self::p('No hubo votaciones.') : implode('', array_map(self::votacion(...), $d['votaciones'], array_keys($d['votaciones']))))
            .self::titulo('Desarrollo').self::p('[Escribe aquí lo que se trató en cada punto.]')
            .self::titulo('Asistentes').self::tabla([['Torre', 'Apartamento', 'Representado por', 'Coeficiente'], ...array_map(fn ($x) => [
                (string) $x->code, (string) $x->unit_code, ($x->representative ?? '').($x->left_at !== null ? ' (se retiró)' : ''), self::porcentaje((float) $x->coefficient),
            ], $d['asistentes'])], true)
            .($d['poderes'] === [] ? '' : self::titulo('Poderes').self::tabla([['Torre', 'Apartamento', 'Apoderado'], ...array_map(fn ($p) => [$p['tower'], $p['apartment'], $p['name']], $d['poderes'])], true))
            .self::titulo('Firmas').self::p('Presidente: ______________________________').self::p('Secretario: ______________________________');

        return self::empacar($xml);
    }

    /** @param  array<string, mixed>  $v */
    private static function votacion(array $v, int $i): string
    {
        $cabeza = self::p(($i + 1).'. '.$v['text'], negrita: true);
        if ($v['result'] === null) {
            return $cabeza.self::p("Votación anulada: {$v['void_reason']}");
        }
        $r = $v['result'];
        $de = $v['threshold_of'] === 'todos' ? 'de todo el conjunto' : 'de los presentes';

        return $cabeza
            .self::p('Se contó por '.$v['basis'].($v['is_secret'] ? ', en votación secreta' : '').'. Se necesitaba '.self::umbral((float) $v['threshold'])." {$de}. Votaron {$r['votaron']} de {$r['podian']} apartamentos.")
            .self::tabla([['Opción', 'Votos', 'Porcentaje'], ...array_map(fn ($o) => [$o['option'], (string) $o['votes'], self::porcentaje((float) $o['percent'])], $r['opciones'])], true)
            .self::p('Resultado: '.match (true) {
                $r['aprobada'] === true => 'aprobada.', $r['aprobada'] === false => 'no aprobada.', $r['ganadora'] !== null => "ganó «{$r['ganadora']}».", default => 'ninguna opción alcanzó.',
            }, negrita: true);
    }

    private static function umbral(float $n): string
    {
        return $n === 50.0 ? 'más de la mitad' : 'al menos el '.self::porcentaje($n);
    }

    private static function porcentaje(float $n): string
    {
        return rtrim(rtrim(number_format($n, 4, ',', '.'), '0'), ',').' %';
    }

    private static function titulo(string $t): string
    {
        return '<w:p><w:pPr><w:keepNext/><w:spacing w:before="280" w:after="80"/></w:pPr>'.self::r($t, 26, true).'</w:p>';
    }

    private static function p(string $t, int $tamano = 22, bool $negrita = false, bool $cursiva = false): string
    {
        return '<w:p><w:pPr><w:spacing w:after="100"/></w:pPr>'.self::r($t, $tamano, $negrita, $cursiva).'</w:p>';
    }

    private static function r(string $t, int $tamano = 22, bool $negrita = false, bool $cursiva = false): string
    {
        // Word no abre el archivo si trae caracteres de control.
        $limpio = htmlspecialchars((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $t), ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return '<w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri"/>'.($negrita ? '<w:b/>' : '').($cursiva ? '<w:i/>' : '')
            ."<w:sz w:val=\"{$tamano}\"/></w:rPr><w:t xml:space=\"preserve\">{$limpio}</w:t></w:r>";
    }

    /** @param  list<list<string>>  $filas */
    private static function tabla(array $filas, bool $conTitulos = false): string
    {
        $bordes = implode('', array_map(fn ($l) => "<w:{$l} w:val=\"single\" w:sz=\"4\" w:color=\"BFBFBF\"/>", ['top', 'left', 'bottom', 'right', 'insideH', 'insideV']));
        $ancho = intdiv(9000, count($filas[0]));
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="9000" w:type="dxa"/><w:tblBorders>'.$bordes.'</w:tblBorders></w:tblPr><w:tblGrid>'.str_repeat("<w:gridCol w:w=\"{$ancho}\"/>", count($filas[0])).'</w:tblGrid>';
        foreach ($filas as $i => $fila) {
            $xml .= '<w:tr><w:trPr><w:cantSplit/>'.($conTitulos && $i === 0 ? '<w:tblHeader/>' : '').'</w:trPr>';
            foreach ($fila as $j => $celda) {
                $xml .= "<w:tc><w:tcPr><w:tcW w:w=\"{$ancho}\" w:type=\"dxa\"/></w:tcPr><w:p>".self::r($celda, 20, $conTitulos ? $i === 0 : $j === 0).'</w:p></w:tc>';
            }
            $xml .= '</w:tr>';
        }

        return $xml.'</w:tbl><w:p/>';
    }

    private static function empacar(string $cuerpo): string
    {
        $cabeza = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $ruta = (string) tempnam(sys_get_temp_dir(), 'acta');
        $zip = new ZipArchive;
        if ($zip->open($ruta, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo armar el acta.');
        }
        $zip->addFromString('[Content_Types].xml', $cabeza.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', $cabeza.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/document.xml', $cabeza.'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$cuerpo
            .'<w:sectPr><w:pgSz w:w="12240" w:h="15840"/><w:pgMar w:top="1440" w:right="1620" w:bottom="1440" w:left="1620" w:header="720" w:footer="720" w:gutter="0"/></w:sectPr></w:body></w:document>');
        $zip->close();
        $contenido = (string) file_get_contents($ruta);
        @unlink($ruta);

        return $contenido;
    }
}
