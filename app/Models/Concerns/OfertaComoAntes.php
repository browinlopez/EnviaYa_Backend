<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Support\UnidadDeVenta;

// La oferta V3 (`business_products`) leída con las claves y unidades de `products_business`.
trait OfertaComoAntes
{
    use NombresDeAntes;

    public function unidadEnLaV3(): string
    {
        return (string) ($this->attributes['sale_unit'] ?? 'unit');
    }

    // 500 en una oferta por libra: precio, porciones y saldo se guardan en gramos.
    public function factorDeLaUnidad(): int
    {
        return UnidadDeVenta::factor($this->attributes['display_unit'] ?? null);
    }

    public function getSaleUnitAttribute(?string $valor): string
    {
        return UnidadDeVenta::deLaV3($valor, $this->attributes['display_unit'] ?? null);
    }

    public function getPriceAttribute(mixed $valor): ?string
    {
        return $valor === null ? null : number_format((float) $valor * $this->factorDeLaUnidad(), 2, '.', '');
    }

    public function getMinQtyAttribute(mixed $valor): ?string
    {
        return $this->enLaUnidadDeAntes($valor);
    }

    public function getStepQtyAttribute(mixed $valor): ?string
    {
        return $this->enLaUnidadDeAntes($valor);
    }

    public function getCostoAttribute(): ?float
    {
        $costo = $this->attributes['unit_cost'] ?? null;

        return $costo === null ? null : round((float) $costo * $this->factorDeLaUnidad(), 4);
    }

    // `amount` contaba lo que se vende por unidad; lo que se mide iba en `stock_weight`.
    public function getAmountAttribute(): int
    {
        return $this->unidadEnLaV3() === 'unit' ? (int) floor($this->disponibleEnLaV3()) : 0;
    }

    public function getStockWeightAttribute(): string
    {
        $peso = $this->unidadEnLaV3() === 'unit' ? 0.0 : $this->disponibleEnLaV3() / $this->factorDeLaUnidad();

        return number_format($peso, 3, '.', '');
    }

    // Lo vendible de la vista (físico menos apartado y menos vencido), como el número de antes.
    abstract protected function disponibleEnLaV3(): float;

    private function enLaUnidadDeAntes(mixed $valor): ?string
    {
        return $valor === null ? null : number_format((float) $valor / $this->factorDeLaUnidad(), 3, '.', '');
    }
}
