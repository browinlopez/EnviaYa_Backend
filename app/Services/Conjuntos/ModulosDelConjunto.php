<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Models\Conjunto\ComplexModule;

// Lo que cada conjunto tiene contratado. Sin fila vale lo de fábrica: nadie pierde lo que ya usaba.
final class ModulosDelConjunto
{
    public const PAQUETES = 'paquetes';

    public const CARTELERA = 'cartelera';

    public const ZONAS = 'zonas';

    public const PQRS = 'pqrs';

    public const MUDANZAS = 'mudanzas';

    public const CENSO = 'censo';

    /** @var array<string, array{nombre: string, de_fabrica: bool}> */
    public const CATALOGO = [
        self::PAQUETES => ['nombre' => 'Paquetes en portería', 'de_fabrica' => true],
        self::CARTELERA => ['nombre' => 'Cartelera', 'de_fabrica' => true],
        self::ZONAS => ['nombre' => 'Zonas comunes', 'de_fabrica' => true],
        self::PQRS => ['nombre' => 'PQRS', 'de_fabrica' => false],
        self::MUDANZAS => ['nombre' => 'Mudanzas', 'de_fabrica' => false],
        self::CENSO => ['nombre' => 'Censo', 'de_fabrica' => false],
    ];

    /** @return array<string, bool> */
    public function estados(int $complexId): array
    {
        $guardados = ComplexModule::where('complex_id', $complexId)->pluck('is_enabled', 'module');

        return collect(self::CATALOGO)->map(fn ($m, $clave) => (bool) ($guardados[$clave] ?? $m['de_fabrica']))->all();
    }

    public function prendido(int $complexId, string $modulo): bool
    {
        return $this->estados($complexId)[$modulo] ?? false;
    }

    /** @return list<string> */
    public function prendidos(int $complexId): array
    {
        return array_keys(array_filter($this->estados($complexId)));
    }

    public function cambiar(int $complexId, string $modulo, bool $prendido, int $quien): void
    {
        ComplexModule::updateOrCreate(
            ['complex_id' => $complexId, 'module' => $modulo],
            ['is_enabled' => $prendido, 'updated_by' => $quien],
        );
    }

    /** @return list<array{module: string, name: string, enabled: bool}> */
    public function paraElPanel(int $complexId): array
    {
        $estados = $this->estados($complexId);

        return collect(self::CATALOGO)
            ->map(fn ($m, $clave) => ['module' => $clave, 'name' => $m['nombre'], 'enabled' => $estados[$clave]])
            ->values()->all();
    }
}
