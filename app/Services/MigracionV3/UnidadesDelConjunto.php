<?php

declare(strict_types=1);

namespace App\Services\MigracionV3;

use App\Services\Conjuntos\UnidadDelConjunto;

/** Torre y apartamento con la normalización de la app (ADR-003 §3), en la conexión del migrador. */
final class UnidadesDelConjunto
{
    /** @var array<string, int> */
    private array $torres = [];

    /** @var array<string, int> */
    private array $unidades = [];

    private int $creadas = 0;

    public function __construct(private readonly Contexto $c) {}

    public function buscarOCrear(int $complexId, ?string $torre, ?string $apartamento): ?int
    {
        $codigoTorre = UnidadDelConjunto::codigoDeTorre($torre);
        $codigoApto = UnidadDelConjunto::codigoDeApartamento($apartamento);

        if ($codigoTorre === null || $codigoApto === null) {
            return null;
        }

        $llaveTorre = $complexId.'|'.$codigoTorre;
        if (! isset($this->torres[$llaveTorre])) {
            $this->creadas += $this->c->db()->table('complex_towers')->insertOrIgnore([
                'complex_id' => $complexId, 'code' => $codigoTorre, 'name' => trim((string) $torre),
            ]);
            $this->torres[$llaveTorre] = (int) $this->c->db()->table('complex_towers')
                ->where('complex_id', $complexId)->where('code', $codigoTorre)->value('id');
        }

        $torreId = $this->torres[$llaveTorre];
        $llave = $torreId.'|'.$codigoApto;
        if (! isset($this->unidades[$llave])) {
            $this->creadas += $this->c->db()->table('complex_units')->insertOrIgnore([
                'complex_id' => $complexId, 'tower_id' => $torreId, 'unit_code' => $codigoApto,
            ]);
            $this->unidades[$llave] = (int) $this->c->db()->table('complex_units')
                ->where('tower_id', $torreId)->where('unit_code', $codigoApto)->value('id');
        }

        return $this->unidades[$llave];
    }

    public function creadas(): int
    {
        return $this->creadas;
    }
}
