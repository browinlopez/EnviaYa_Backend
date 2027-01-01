<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Business;
use App\Models\Business\BusinessUserAffiliation;
use App\Models\User\UserAddress;
use Illuminate\Support\Collection;

// Regla del dueño (2026-12-04): solo tiendas que llegan a la dirección, y tres por tipo alrededor.
class AfiliacionPorUbicacion
{
    public const POR_TIPO = 3;

    public const SIN_DIRECCION = 'sin_direccion';

    public const FUERA_DE_COBERTURA = 'fuera_de_cobertura';

    public const TOPE_POR_TIPO = 'tope_por_tipo';

    // Mismas palabras que la app (`vocabulario.ts`), con el género para «afiliadas/afiliados».
    private const PALABRAS = [
        1 => ['Esta tienda', 'tiendas', 'afiliadas'],
        2 => ['Esta droguería', 'droguerías', 'afiliadas'],
        3 => ['Este restaurante', 'restaurantes', 'afiliados'],
        4 => ['Este almacén', 'almacenes', 'afiliados'],
    ];

    public function __construct(private readonly TarifaPorDistancia $distancias) {}

    /**
     * @return array{address_id: int|null}|array{reason: string, message: string, limite?: int, tipo?: int}
     */
    public function decidir(int $userId, Business $negocio, ?int $addressId, bool $esElMismo): array
    {
        $guardadas = UserAddress::where('user_id', $userId)->where('status', 1);

        // Decisión del dueño (2026-12-05): sin dirección se afilia igual y el tope de tres es global.
        if (! $guardadas->exists()) {
            return $this->sinDireccion($userId, $negocio, $esElMismo);
        }

        $direcciones = $guardadas
            ->when($addressId !== null, fn ($q) => $q->whereKey($addressId))
            ->get(['id', 'latitude', 'longitude']);

        if ($direcciones->isEmpty()) {
            return $this->rechazo(self::SIN_DIRECCION, $esElMismo
                ? 'Esa dirección ya no está guardada. Elige otra y vuelve a intentarlo.'
                : 'Esa dirección del cliente ya no está guardada.');
        }

        $tipo = (int) $negocio->type;
        [$esta, $plural, $afiliadas] = self::PALABRAS[$tipo] ?? ['Este negocio', 'negocios', 'afiliados'];
        $cubiertas = $this->queLlegan($negocio, $direcciones);

        if ($cubiertas->isEmpty()) {
            return $this->rechazo(self::FUERA_DE_COBERTURA, $esElMismo
                ? "{$esta} no llega a tu dirección, por eso no te puedes afiliar."
                : 'Tu negocio no llega a ninguna dirección de este cliente, por eso no se puede afiliar.');
        }

        // Donde trabaja no cuenta para el tope (ADR-011): ahí compra como empleado, no como vecino.
        $otras = BusinessUserAffiliation::where('user_id', $userId)
            ->where('business_id', '<>', $negocio->getKey())
            ->where('is_employee', false)
            ->whereHas('business', fn ($q) => $q->where('business_category_id', $tipo))
            ->with('business:id,latitude,longitude')
            ->get()
            ->pluck('business')
            ->filter();

        // Por cobertura y no por la dirección guardada: si llega a dos direcciones, cuenta en ambas.
        foreach ($cubiertas as $direccion) {
            $alrededor = $otras->filter(fn (Business $b) => $this->llega($b, $direccion))->count();

            if ($alrededor < self::POR_TIPO) {
                return ['address_id' => (int) $direccion->address_id];
            }
        }

        return $this->rechazo(self::TOPE_POR_TIPO, $esElMismo
            ? 'Ya tienes '.self::POR_TIPO." {$plural} {$afiliadas} cerca de esta dirección."
            : 'Este cliente ya tiene '.self::POR_TIPO." {$plural} {$afiliadas} cerca de su dirección.")
            + ['limite' => self::POR_TIPO, 'tipo' => $tipo];
    }

    /** @return array{address_id: null}|array{reason: string, message: string, limite: int, tipo: int} */
    private function sinDireccion(int $userId, Business $negocio, bool $esElMismo): array
    {
        $tipo = (int) $negocio->type;
        [, $plural, $afiliadas] = self::PALABRAS[$tipo] ?? ['Este negocio', 'negocios', 'afiliados'];

        $todas = BusinessUserAffiliation::where('user_id', $userId)
            ->where('business_id', '<>', $negocio->getKey())
            ->where('is_employee', false)
            ->whereHas('business', fn ($q) => $q->where('business_category_id', $tipo))
            ->count();

        if ($todas < self::POR_TIPO) {
            return ['address_id' => null];
        }

        return $this->rechazo(self::TOPE_POR_TIPO, $esElMismo
            ? 'Ya tienes '.self::POR_TIPO." {$plural} {$afiliadas}."
            : 'Este cliente ya tiene '.self::POR_TIPO." {$plural} {$afiliadas}.")
            + ['limite' => self::POR_TIPO, 'tipo' => $tipo];
    }

    /**
     * @param  Collection<int, UserAddress>  $direcciones
     * @return Collection<int, UserAddress>
     */
    private function queLlegan(Business $negocio, Collection $direcciones): Collection
    {
        // La más cercana primero: si no se eligió dirección, la afiliación queda en la más natural.
        return $direcciones
            ->filter(fn (UserAddress $d) => $this->llega($negocio, $d))
            ->sortBy(fn (UserAddress $d) => $this->km($negocio, $d) ?? PHP_FLOAT_MAX)
            ->values();
    }

    // El mismo criterio que el listado y el pedido: `reparteHasta` sobre la distancia en línea recta.
    private function llega(Business $negocio, UserAddress $direccion): bool
    {
        return $this->distancias->reparteHasta($this->km($negocio, $direccion));
    }

    private function km(Business $negocio, UserAddress $direccion): ?float
    {
        return $this->distancias->kilometros(
            $negocio->latitude !== null ? (float) $negocio->latitude : null,
            $negocio->longitude !== null ? (float) $negocio->longitude : null,
            $direccion->latitude !== null ? (float) $direccion->latitude : null,
            $direccion->longitude !== null ? (float) $direccion->longitude : null,
        );
    }

    /** @return array{reason: string, message: string} */
    private function rechazo(string $razon, string $mensaje): array
    {
        return ['reason' => $razon, 'message' => $mensaje];
    }
}
