<?php

declare(strict_types=1);

namespace App\Services\Negocios;

use App\Models\Business;
use App\Models\Organization;

/** La organización (razón social y NIT) del negocio, creada o corregida al guardarlo (ADR-003). */
class OrganizacionDelNegocio
{
    public function preparar(Business $negocio): void
    {
        $pendiente = $negocio->organizacionPorGuardar();
        $actual = $negocio->organization_id ? $negocio->organization : null;
        $nombreAntes = (string) ($negocio->getOriginal('name') ?? $negocio->name);

        // Sin cambios de datos legales ni de un nombre que hacía de razón social, no hay nada que tocar.
        if ($actual && $pendiente === [] && ! ($negocio->isDirty('name') && $actual->legal_name === $nombreAntes)) {
            return;
        }

        $razon = array_key_exists('legal_name', $pendiente)
            ? $pendiente['legal_name']
            : ($actual && $actual->legal_name !== $nombreAntes ? $actual->legal_name : null);
        $nit = array_key_exists('tax_id', $pendiente) ? $pendiente['tax_id'] : $actual?->tax_id;
        $datos = ['legal_name' => $razon ?? (string) $negocio->name, 'tax_id' => $nit];

        $negocio->setRelation('organization', $this->organizacion($negocio, $actual, $datos, $razon !== null));
        $negocio->organization_id = (int) $negocio->organization->getKey();
        $negocio->olvidarOrganizacionPorGuardar();
    }

    /** @param array{legal_name: string, tax_id: string|null} $datos */
    private function organizacion(Business $negocio, ?Organization $actual, array $datos, bool $conRazon): Organization
    {
        $pais = Organization::idDeColombia();

        // El NIT es único por país: dos locales con el mismo NIT son la misma persona jurídica.
        $conEseNit = $datos['tax_id'] === null ? null
            : Organization::where('country_id', $pais)->where('tax_id', $datos['tax_id'])->first();

        if ($conEseNit) {
            $propia = $conEseNit->is($actual) && ! $this->compartida($conEseNit, $negocio);

            if ($propia || $conRazon) {
                $conEseNit->update($propia ? $datos : ['legal_name' => $datos['legal_name']]);
            }

            return $conEseNit;
        }

        if ($actual && ! $this->compartida($actual, $negocio)) {
            $actual->update($datos);

            return $actual;
        }

        return Organization::create($datos + ['country_id' => $pais]);
    }

    private function compartida(Organization $organizacion, Business $negocio): bool
    {
        return Business::where('organization_id', $organizacion->getKey())
            ->when($negocio->exists, fn ($q) => $q->whereKeyNot($negocio->getKey()))
            ->exists();
    }
}
