<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Buyer\ResidentialComplex;
use App\Models\User\UserAddress;
use Illuminate\Support\Str;

// Lo que la app ofrece al guardar la dirección en un conjunto: solo códigos, nada de quién vive.
class CatalogoDelConjunto
{
    private const TOPE_TORRES = 200;

    private const TOPE_UNIDADES = 5000;

    // Lo que la gente antepone al número; «Torre 2», «T2» y «torre 02» son la torre «2».
    private const TORRE = '/^(?:(?:TORRE|BLOQUE|INTERIOR|EDIFICIO)\s*[-#.:]?\s*|(?:TOR|TO|T|BLQ|BL|INT)\s*[-#.:]?\s*(?=\d))/u';

    private const APARTAMENTO = '/^(?:(?:APARTAMENTO|APTO|APT|AP|CASA|UNIDAD)\s*[-#.:]?\s*(?=\S))/u';

    /**
     * @return array{complex_id: int, towers_count: int|null, apartments_per_tower: int|null, towers: list<array{code: string, units: list<string>}>}|null
     */
    public function de(int $complexId): ?array
    {
        $conjunto = ResidentialComplex::query()->where('state', 1)->find($complexId);

        if ($conjunto === null) {
            return null;
        }

        // En Devs no hay tabla de torres: salen de las direcciones activas guardadas en el conjunto.
        $porTorre = [];
        UserAddress::query()
            ->where('complex_id', $complexId)
            ->where('state', true)
            ->whereNotNull('tower')
            ->limit(self::TOPE_UNIDADES)
            ->get(['tower', 'apartment'])
            ->each(function (UserAddress $d) use (&$porTorre) {
                $torre = self::codigo($d->tower, self::TORRE);

                if ($torre === null || (! isset($porTorre[$torre]) && count($porTorre) >= self::TOPE_TORRES)) {
                    return;
                }

                $porTorre[$torre] ??= [];
                $apto = self::codigo($d->apartment, self::APARTAMENTO);

                if ($apto !== null) {
                    $porTorre[$torre][$apto] = true;
                }
            });

        return [
            'complex_id' => $complexId,
            'towers_count' => $conjunto->towers_count !== null ? (int) $conjunto->towers_count : null,
            'apartments_per_tower' => $conjunto->apartments_per_tower !== null ? (int) $conjunto->apartments_per_tower : null,
            'towers' => $this->armar($porTorre, $conjunto->towers_count !== null ? (int) $conjunto->towers_count : null),
        ];
    }

    private static function codigo(?string $texto, string $prefijo): ?string
    {
        $limpio = Str::upper(Str::ascii(trim((string) $texto)));
        $limpio = (string) preg_replace('/\s+/', ' ', $limpio);
        $limpio = (string) preg_replace($prefijo, '', $limpio);
        $limpio = (string) preg_replace('/[^A-Z0-9]/', '', $limpio);

        if ($limpio === '' || strlen($limpio) > 20) {
            return null;
        }

        return ctype_digit($limpio) ? (string) (int) $limpio : $limpio;
    }

    /**
     * @param  array<string, array<string, true>>  $porTorre
     * @return list<array{code: string, units: list<string>}>
     */
    private function armar(array $porTorre, ?int $torresDeclaradas): array
    {
        // Si las torres reales son números, las declaradas por el administrador completan las que faltan.
        $soloNumeros = array_filter(array_keys($porTorre), fn ($c) => ! ctype_digit((string) $c)) === [];

        if ($soloNumeros && $torresDeclaradas !== null && $torresDeclaradas > 0) {
            foreach (range(1, min($torresDeclaradas, self::TOPE_TORRES)) as $n) {
                $porTorre[(string) $n] ??= [];
            }
        }

        $codigos = array_map('strval', array_keys($porTorre));
        natcasesort($codigos);

        return array_values(array_map(function (string $codigo) use ($porTorre) {
            $unidades = array_map('strval', array_keys($porTorre[$codigo]));
            natcasesort($unidades);

            return ['code' => $codigo, 'units' => array_values($unidades)];
        }, $codigos));
    }
}
