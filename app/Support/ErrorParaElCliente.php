<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\FalloDeLaPasarela;
use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

// QueryException es RuntimeException: atraparla junto a las nuestras mandaba el SQL al teléfono.
final class ErrorParaElCliente
{
    public const GENERICO = 'No pudimos completar la operación. Inténtalo de nuevo.';

    public static function mensaje(Throwable $e, string $generico = self::GENERICO): string
    {
        if (self::esNuestro($e)) {
            return $e->getMessage();
        }

        report($e);

        return $generico;
    }

    // Lo que nace en vendor/ (Eloquent, PDO, Guzzle) no se escribió para el cliente: puede traer datos.
    public static function esNuestro(Throwable $e): bool
    {
        if ($e instanceof QueryException || $e instanceof PDOException || $e instanceof FalloDeLaPasarela) {
            return false;
        }

        $vendor = rtrim(str_replace('\\', '/', base_path('vendor')), '/').'/';

        return ! str_starts_with(str_replace('\\', '/', $e->getFile()), $vendor);
    }
}
