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

    public const CONVIVENCIA = 'convivencia';

    public const CARTERA = 'cartera';

    public const RECAUDO = 'recaudo';

    public const CONTABILIDAD = 'contabilidad';

    public const ASAMBLEA = 'asamblea';

    public const NO_HABILITADO = 'Este módulo no lo tiene habilitado tu conjunto.';

    // Los de `en_revision` no se prenden hasta que el abogado los apruebe: quitar la marca los libera.
    /** @var array<string, array{nombre: string, de_fabrica: bool, en_revision?: bool, necesita?: string}> */
    public const CATALOGO = [
        self::PAQUETES => ['nombre' => 'Paquetes en portería', 'de_fabrica' => true],
        self::CARTELERA => ['nombre' => 'Cartelera', 'de_fabrica' => true],
        self::ZONAS => ['nombre' => 'Zonas comunes', 'de_fabrica' => true],
        self::PQRS => ['nombre' => 'PQRS', 'de_fabrica' => false],
        self::MUDANZAS => ['nombre' => 'Mudanzas', 'de_fabrica' => false],
        self::CENSO => ['nombre' => 'Censo', 'de_fabrica' => false],
        self::CONVIVENCIA => ['nombre' => 'Convivencia', 'de_fabrica' => false, 'en_revision' => true],
        self::CARTERA => ['nombre' => 'Cartera', 'de_fabrica' => false, 'en_revision' => true],
        // Sin la cartera no hay saldo que baje.
        self::RECAUDO => ['nombre' => 'Recaudo', 'de_fabrica' => false, 'en_revision' => true, 'necesita' => self::CARTERA],
        self::CONTABILIDAD => ['nombre' => 'Contabilidad', 'de_fabrica' => false],
        // Sin el censo no se sabe quién es dueño.
        self::ASAMBLEA => ['nombre' => 'Asamblea', 'de_fabrica' => false, 'en_revision' => true, 'necesita' => self::CENSO],
    ];

    /** @return array<string, bool> */
    public function estados(int $complexId): array
    {
        $guardados = ComplexModule::where('complex_id', $complexId)->pluck('is_enabled', 'module');

        $suyos = collect(self::CATALOGO)->map(fn ($m, $clave) => (bool) ($guardados[$clave] ?? $m['de_fabrica']))->all();

        return collect($suyos)->map(fn ($si, $clave) => $si && ($suyos[self::CATALOGO[$clave]['necesita'] ?? $clave]))->all();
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

    public static function enRevision(string $modulo): bool
    {
        return self::CATALOGO[$modulo]['en_revision'] ?? false;
    }

    // Todos, también los apagados: la app los muestra y dice que el conjunto no los tiene.
    /** @return list<array{module: string, name: string, enabled: bool}> */
    public function paraElVecino(int $complexId): array
    {
        $estados = $this->estados($complexId);

        return collect(self::CATALOGO)
            ->map(fn ($m, $clave) => ['module' => $clave, 'name' => $m['nombre'], 'enabled' => $estados[$clave]])->values()->all();
    }

    /** @return list<array{module: string, name: string, enabled: bool, locked: bool}> */
    public function paraElPanel(int $complexId): array
    {
        $estados = $this->estados($complexId);

        return collect(self::CATALOGO)
            ->map(fn ($m, $clave) => ['module' => $clave, 'name' => $m['nombre'], 'enabled' => $estados[$clave], 'locked' => self::enRevision($clave)])
            ->values()->all();
    }
}
