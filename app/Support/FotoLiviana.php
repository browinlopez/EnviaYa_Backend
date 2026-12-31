<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\UploadedFile;

// Un comprobante se lee igual a 1.600 px y pesa diez veces menos en la nube.
final class FotoLiviana
{
    private const LADO = 1600;

    private const CALIDAD = 78;

    // Descomprimida ocupa 4 bytes por punto: más grande podría dejar sin memoria al servidor.
    private const TOPE_DE_PUNTOS = 30_000_000;

    // Devuelve el JPG reducido, o null si conviene guardar el archivo como llegó.
    public static function de(UploadedFile $archivo): ?string
    {
        $medida = @getimagesize($archivo->getRealPath());
        if ($medida === false || $medida[0] * $medida[1] > self::TOPE_DE_PUNTOS || ! function_exists('imagecreatefromstring')) {
            return null;
        }
        $foto = @imagecreatefromstring((string) file_get_contents($archivo->getRealPath()));
        if ($foto === false) {
            return null;
        }
        $foto = self::derecha($foto, $archivo);
        [$ancho, $alto] = [imagesx($foto), imagesy($foto)];
        $escala = min(1, self::LADO / max($ancho, $alto));
        [$w, $h] = [max(1, (int) round($ancho * $escala)), max(1, (int) round($alto * $escala))];
        $lienzo = imagecreatetruecolor($w, $h);
        // Un PNG transparente saldría negro al volverlo JPG.
        imagefill($lienzo, 0, 0, (int) imagecolorallocate($lienzo, 255, 255, 255));
        imagecopyresampled($lienzo, $foto, 0, 0, 0, 0, $w, $h, $ancho, $alto);
        ob_start();
        imagejpeg($lienzo, null, self::CALIDAD);
        $jpg = (string) ob_get_clean();

        return $jpg !== '' && strlen($jpg) < (int) $archivo->getSize() ? $jpg : null;
    }

    // El celular guarda la foto acostada y anota el giro aparte: al reducirla, ese dato se pierde.
    private static function derecha(\GdImage $foto, UploadedFile $archivo): \GdImage
    {
        $grados = [3 => 180, 6 => -90, 8 => 90][self::giro($archivo)] ?? 0;

        return $grados === 0 ? $foto : (imagerotate($foto, $grados, 0) ?: $foto);
    }

    // El servidor no trae la extensión exif: se busca la marca a mano.
    private static function giro(UploadedFile $archivo): int
    {
        $b = (string) file_get_contents($archivo->getRealPath(), false, null, 0, 65536);
        $i = strpos($b, "Exif\0\0");
        if ($i === false) {
            return 1;
        }
        $t = substr($b, $i + 6);
        $orden = str_starts_with($t, 'II') ? 'v' : 'n';
        $n = strlen($t) > 10 ? (int) unpack($orden, $t, 8)[1] : 0;
        for ($k = 0; $k < $n && 10 + $k * 12 + 10 <= strlen($t); $k++) {
            $en = 10 + $k * 12;
            if (unpack($orden, $t, $en)[1] === 0x0112) {
                return (int) unpack($orden, $t, $en + 8)[1];
            }
        }

        return 1;
    }
}
