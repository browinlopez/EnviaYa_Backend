<?php

declare(strict_types=1);

namespace App\Models\Concerns;

/**
 * @property-read array<string, array{0: string, 1: ?string}> $nombresDeAntes
 */
trait NombresDeAntes
{
    // La API publicada lee los nombres de MySQL; el modelo los traduce a las columnas V3 y vuelta.
    public function getAttribute($key)
    {
        $alias = is_string($key) ? ($this->nombresDeAntes[$key] ?? null) : null;

        return $alias === null
            ? parent::getAttribute($key)
            : self::comoAntes(parent::getAttribute($alias[0]), $alias[1]);
    }

    public function setAttribute($key, $value)
    {
        $alias = is_string($key) ? ($this->nombresDeAntes[$key] ?? null) : null;

        if ($alias === null) {
            return parent::setAttribute($key, $value);
        }

        return parent::setAttribute($alias[0], match ($alias[1]) {
            'bool', 'boolean' => $value === null ? null : (bool) $value,
            'int' => $value === null ? null : (int) $value,
            default => $value,
        });
    }

    /** @return array<string, mixed> */
    public function toArray()
    {
        $datos = parent::toArray();

        foreach ($this->nombresDeAntes as $alias => [$columna, $tipo]) {
            if (array_key_exists($columna, $datos)) {
                $datos[$alias] = self::comoAntes($datos[$columna], $tipo);
                unset($datos[$columna]);
            }
        }

        return $datos;
    }

    // MySQL guardaba casi todas como tinyint: la respuesta sigue diciendo 0 o 1 salvo «boolean».
    private static function comoAntes(mixed $valor, ?string $tipo): mixed
    {
        if ($valor === null || $tipo === null) {
            return $valor;
        }

        return $tipo === 'boolean' ? (bool) $valor : (int) $valor;
    }
}
