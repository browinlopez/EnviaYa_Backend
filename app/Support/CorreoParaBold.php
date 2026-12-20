<?php

declare(strict_types=1);

namespace App\Support;

// Bold rechaza el cobro entero si el correo del cliente no le parece válido (PI_001).
final class CorreoParaBold
{
    // Dominios reservados que Bold no acepta aunque tengan forma de correo.
    private const RESERVADOS = ['test', 'example', 'invalid', 'localhost', 'local'];

    public const DE_RESPALDO = 'pagos@vecipaya.com';

    public static function valido(?string $correo): bool
    {
        $correo = trim((string) $correo);
        if ($correo === '' || filter_var($correo, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        $dominio = strtolower(substr((string) strrchr($correo, '@'), 1));
        $tld = substr((string) strrchr($dominio, '.'), 1);

        return str_contains($dominio, '.') && strlen($tld) >= 2 && ! in_array($tld, self::RESERVADOS, true);
    }

    public static function mensaje(?string $correo): string
    {
        return 'Tu correo «'.trim((string) $correo).'» no es válido para pagar en línea. '
            .'Corrígelo en tu perfil, en Información personal, o paga en efectivo.';
    }
}
