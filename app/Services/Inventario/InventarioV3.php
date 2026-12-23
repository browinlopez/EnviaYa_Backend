<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use App\Models\Product\Lote;
use App\Models\Product\ProductBusiness;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

// El único que mueve el saldo: escribe movimientos y reservas; los triggers V3 hacen el resto.
final class InventarioV3
{
    public const HORAS_DE_LA_RESERVA = 48;

    private const INTENTOS = 3;

    /** @return array{on_hand: float, reserved: float, fisico: float, vendible: float}|null */
    public function saldo(int $ofertaId): ?array
    {
        $fila = DB::table('v_inventory_availability')->where('business_product_id', $ofertaId)
            ->first(['on_hand', 'reserved', 'physical_available', 'sellable_available']);

        return $fila === null ? null : [
            'on_hand' => (float) $fila->on_hand,
            'reserved' => (float) $fila->reserved,
            'fisico' => (float) $fila->physical_available,
            'vendible' => (float) $fila->sellable_available,
        ];
    }

    // El saldo con que nace una oferta; en cero no crea nada para que aún pueda cambiar de unidad.
    public function abrir(ProductBusiness $oferta, float $saldo, ?int $autor): ?int
    {
        $cantidad = $this->enLaV3($oferta, $saldo);

        if ($this->tieneSaldo($oferta)) {
            return $this->ajustarA($oferta, $saldo, $autor);
        }

        if ($cantidad <= 0) {
            return null;
        }

        return DB::transaction(function () use ($oferta, $cantidad, $autor) {
            $this->crearFilaDeSaldo($oferta);

            return $this->mover($oferta, 'opening', $cantidad, 'apertura', $autor, 'Existencias iniciales');
        });
    }

    // «Tengo N» compara con lo libre (el `amount` de antes); el conteo, `$fisico`, con lo que hay.
    public function ajustarA(ProductBusiness $oferta, float $saldoNuevo, ?int $autor, ?string $clave = null, bool $fisico = false): ?int
    {
        $objetivo = $this->enLaV3($oferta, $saldoNuevo);

        if (! $this->tieneSaldo($oferta)) {
            return $objetivo > 0 ? $this->abrir($oferta, $saldoNuevo, $autor) : null;
        }

        for ($intento = 1; ; $intento++) {
            $fila = DB::table('inventory_stocks')->where('business_product_id', $oferta->id)
                ->first(['on_hand', 'reserved']);
            $base = (float) $fila->on_hand - ($fisico ? 0.0 : (float) $fila->reserved);
            $delta = round($objetivo - $base, 3);

            if ($delta == 0.0) {
                return null;
            }

            // La versión es el último movimiento: dos ajustes sobre el mismo saldo chocan en el único.
            $version = (int) DB::table('inventory_movements')->where('business_product_id', $oferta->id)->max('id');
            $evento = $clave !== null ? "ajuste:{$clave}" : "ajuste:v{$version}";
            $tipo = $delta > 0 ? 'adjustment_in' : 'adjustment_out';

            try {
                return $this->mover($oferta, $tipo, $delta, $evento, $autor, 'Ajuste del dueño');
            } catch (UniqueConstraintViolationException $e) {
                if ($clave !== null) {
                    return null;
                }

                if ($intento >= self::INTENTOS) {
                    throw $e;
                }
            }
        }
    }

    // El renglón de recepción va en la misma transacción: lo exige un trigger diferido.
    public function recibir(ProductBusiness $oferta, float $cantidadV3, string $evento, ?int $autor, ?float $costo): int
    {
        $this->crearFilaDeSaldo($oferta);
        $this->promediar($oferta, $cantidadV3, $costo);

        $loteId = Lote::where('business_product_id', $oferta->id)->value('id');

        return (int) DB::table('inventory_movements')->insertGetId([
            'business_product_id' => $oferta->id,
            'batch_id' => $loteId,
            'movement_type' => 'purchase',
            'quantity_delta' => $cantidadV3,
            'unit_cost' => $costo,
            'event_key' => $evento,
            'notes' => 'Compra recibida',
            'created_by' => $autor,
        ]);
    }

    // Promedio ponderado antes de la entrada; lo vendido de más (stock negativo) cuenta como cero.
    public function promediar(ProductBusiness $oferta, float $cantidadV3, ?float $costo): void
    {
        if ($costo === null || $cantidadV3 <= 0) {
            return;
        }

        DB::transaction(function () use ($oferta, $cantidadV3, $costo) {
            // La fila de la oferta es la cerradura: el rol de la app no puede bloquear `inventory_stocks`.
            $fila = DB::table('business_products')->where('id', $oferta->id)->lockForUpdate()->first(['avg_cost', 'unit_cost']);
            $fisico = max((float) DB::table('inventory_stocks')->where('business_product_id', $oferta->id)->value('on_hand'), 0.0);
            $antes = $fila->avg_cost ?? $fila->unit_cost;
            // Sin costo previo, lo que ya había vale lo mismo que lo que entra.
            $antes = $antes === null ? $costo : (float) $antes;
            $nuevo = ($fisico * $antes + $cantidadV3 * $costo) / ($fisico + $cantidadV3);

            DB::table('business_products')->where('id', $oferta->id)->update(['avg_cost' => round($nuevo, 4)]);
        });
    }

    // Un lote sin código por oferta; al nacer se lleva el saldo suelto para que la vista lo vea vencer.
    public function fijarVencimiento(ProductBusiness $oferta, ?string $fecha, ?int $autor): void
    {
        DB::transaction(function () use ($oferta, $fecha, $autor) {
            $lote = Lote::where('business_product_id', $oferta->id)->first();

            if ($lote !== null || $fecha === null) {
                $lote?->forceFill(['expiration_date' => $fecha])->save();

                return;
            }

            $lote = Lote::create([
                'business_product_id' => $oferta->id,
                'lot_code' => Lote::CODIGO,
                'expiration_date' => $fecha,
            ]);
            $oferta->setRelation('lote', $lote);

            $suelto = round($this->saldoDelLote($oferta->id, null), 3);

            if ($suelto > 0) {
                $this->mover($oferta, 'adjustment_out', -$suelto, "lote:{$lote->id}:sale", $autor, 'Al lote', null);
                $this->mover($oferta, 'adjustment_in', $suelto, "lote:{$lote->id}:entra", $autor, 'Al lote', $lote->id);
            }
        });
    }

    // Aparta la línea entera de una venta (`sale_items`, ya en unidades de la V3).
    public function reservar(int $lineaId, ?CarbonInterface $vence = null): int
    {
        $linea = DB::table('sale_items')->where('id', $lineaId)->first();
        $this->asegurarFilaDeSaldo($linea);
        $loteId = $this->loteVendible((int) $linea->business_product_id);

        return $this->comoSinExistencias(fn () => DB::transaction(fn () => (int) DB::table('inventory_reservations')
            ->insertGetId([
                'business_product_id' => $linea->business_product_id,
                'sale_id' => $linea->sale_id,
                'sale_item_id' => $linea->id,
                'business_id' => $linea->business_id,
                'product_id' => $linea->product_id,
                'quantity' => $linea->quantity,
                'status' => 'active',
                'expires_at' => $vence ?? now()->addHours(self::HORAS_DE_LA_RESERVA),
                'batch_id' => $loteId,
            ])));
    }

    public function liberar(int $lineaId): int
    {
        return DB::transaction(fn () => DB::table('inventory_reservations')
            ->where('sale_item_id', $lineaId)->where('status', 'active')
            ->update(['status' => 'released']));
    }

    // Al entregar: un movimiento `sale` por reserva; el trigger la marca consumida y baja el físico.
    public function consumir(int $lineaId, ?int $autor): int
    {
        $reservas = DB::table('inventory_reservations')->where('sale_item_id', $lineaId)
            ->where('status', 'active')->orderBy('id')->get();

        return $this->comoSinExistencias(fn () => DB::transaction(function () use ($reservas, $autor) {
            foreach ($reservas as $r) {
                DB::table('inventory_movements')->insert([
                    'business_product_id' => $r->business_product_id,
                    'batch_id' => $r->batch_id,
                    'reservation_id' => $r->id,
                    'sale_item_id' => $r->sale_item_id,
                    'movement_type' => 'sale',
                    'quantity_delta' => -(float) $r->quantity,
                    'event_key' => "venta:reserva:{$r->id}",
                    'created_by' => $autor,
                ]);
            }

            return $reservas->count();
        }));
    }

    // Excepción aprobada (ADR-005): el mostrador descuenta sin apartar y el saldo puede ser negativo.
    public function venderEnMostrador(int $lineaId, ?int $autor): int
    {
        $linea = DB::table('sale_items')->where('id', $lineaId)->first();
        $this->asegurarFilaDeSaldo($linea);

        return DB::transaction(fn () => (int) DB::table('inventory_movements')->insertGetId([
            'business_product_id' => $linea->business_product_id,
            'batch_id' => $this->loteVendible((int) $linea->business_product_id),
            'sale_item_id' => $linea->id,
            'movement_type' => 'sale',
            'quantity_delta' => -(float) $linea->quantity,
            'event_key' => "mostrador:linea:{$linea->id}",
            'created_by' => $autor,
        ]));
    }

    // Una venta no se frena por saldo (ADR-005): la oferta sin existencias registradas estrena su fila.
    private function asegurarFilaDeSaldo(object $linea): void
    {
        DB::table('inventory_stocks')->insertOrIgnore([
            'business_product_id' => $linea->business_product_id,
            'unit_code' => $linea->sale_unit,
        ]);
    }

    // Un lote vencido no se vende: lo de una venta sale entonces del saldo suelto.
    private function loteVendible(int $ofertaId): ?int
    {
        $lote = Lote::where('business_product_id', $ofertaId)->first();

        return $lote === null || ($lote->expiration_date !== null && $lote->expiration_date->lt(now()->startOfDay()))
            ? null
            : (int) $lote->id;
    }

    // Antes de cambiar la unidad: el saldo de cada lote sale entero, salvo que haya pedidos en curso.
    public function vaciarParaCambiarDeUnidad(ProductBusiness $oferta): void
    {
        $enCurso = DB::table('sale_items as i')->join('sales as s', 's.id', '=', 'i.sale_id')
            ->where('i.business_product_id', $oferta->id)
            ->where(fn ($q) => $q->whereIn('s.status', ['pending', 'confirmed'])
                ->orWhere(fn ($d) => $d->where('s.status', 'draft')->where('s.created_at', '>', now()->subDay())))
            ->exists();
        $apartado = DB::table('inventory_reservations')->where('business_product_id', $oferta->id)
            ->where('status', 'active')->exists();

        if ($enCurso || $apartado) {
            throw new UnidadQueNoCambia('Este producto está en pedidos que aún no se entregan. '
                .'Cambia cómo lo vendes cuando se entreguen.');
        }

        if (! $this->tieneSaldo($oferta)) {
            return;
        }

        $porLote = DB::table('inventory_movements')->where('business_product_id', $oferta->id)
            ->groupBy('batch_id')->selectRaw('batch_id, sum(quantity_delta) as saldo')->get();
        $version = (int) DB::table('inventory_movements')->where('business_product_id', $oferta->id)->max('id');

        foreach ($porLote as $lote) {
            $delta = -round((float) $lote->saldo, 3);

            if ($delta == 0.0) {
                continue;
            }

            $this->mover($oferta, $delta > 0 ? 'adjustment_in' : 'adjustment_out', $delta,
                'cambio-de-unidad:v'.$version.':'.($lote->batch_id ?? 'suelto'), null,
                'Cambia cómo se vende: salen las existencias anteriores', $lote->batch_id === null ? null : (int) $lote->batch_id);
        }
    }

    public function tieneSaldo(ProductBusiness $oferta): bool
    {
        return DB::table('inventory_stocks')->where('business_product_id', $oferta->id)->exists();
    }

    // De la unidad de la app a la V3: libras a gramos; lo que va por unidad no admite decimales.
    public function enLaV3(ProductBusiness $oferta, float $saldo): float
    {
        $cantidad = round($saldo * $oferta->factorDeLaUnidad(), 3);

        if ($cantidad < 0 || ($oferta->unidadEnLaV3() === 'unit' && $cantidad != floor($cantidad))) {
            throw new CantidadInvalida('La cantidad no es válida para cómo se vende este producto.');
        }

        return $cantidad;
    }

    private function crearFilaDeSaldo(ProductBusiness $oferta): void
    {
        DB::table('inventory_stocks')->insertOrIgnore([
            'business_product_id' => $oferta->id,
            'unit_code' => $oferta->unidadEnLaV3(),
        ]);
    }

    // Merma, ajuste o traslado con motivo; la misma clave dos veces devuelve el primero.
    /** @return array{id: int, repetido: bool} */
    public function registrar(
        ProductBusiness $oferta,
        string $tipo,
        float $delta,
        string $evento,
        ?int $autor,
        ?string $nota,
        ?string $motivo,
        ?float $costo = null,
    ): array {
        $ya = DB::table('inventory_movements')->where('business_product_id', $oferta->id)->where('event_key', $evento)->value('id');
        if ($ya !== null) {
            return ['id' => (int) $ya, 'repetido' => true];
        }

        $this->crearFilaDeSaldo($oferta);

        try {
            return ['id' => $this->mover($oferta, $tipo, $delta, $evento, $autor, $nota, false, $motivo, $costo), 'repetido' => false];
        } catch (UniqueConstraintViolationException) {
            $id = DB::table('inventory_movements')->where('business_product_id', $oferta->id)->where('event_key', $evento)->value('id');

            return ['id' => (int) $id, 'repetido' => true];
        }
    }

    private function mover(
        ProductBusiness $oferta,
        string $tipo,
        float $delta,
        string $evento,
        ?int $autor,
        ?string $nota,
        int|false|null $loteId = false,
        ?string $motivo = null,
        ?float $costo = null,
    ): int {
        $loteId = $loteId === false ? Lote::where('business_product_id', $oferta->id)->value('id') : $loteId;

        return $this->comoSinExistencias(fn () => DB::transaction(fn () => (int) DB::table('inventory_movements')
            ->insertGetId([
                'business_product_id' => $oferta->id,
                'batch_id' => $loteId,
                'movement_type' => $tipo,
                'quantity_delta' => $delta,
                'unit_cost' => $costo,
                'event_key' => $evento,
                'notes' => $nota,
                'reason' => $motivo,
                'created_by' => $autor,
            ])));
    }

    private function saldoDelLote(int $ofertaId, ?int $loteId): float
    {
        $movido = (float) DB::table('inventory_movements')->where('business_product_id', $ofertaId)
            ->where('batch_id', $loteId)->sum('quantity_delta');
        $apartado = (float) DB::table('inventory_reservations')->where('business_product_id', $ofertaId)
            ->where('batch_id', $loteId)->where('status', 'active')->sum('quantity');

        return $movido - $apartado;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $escribir
     * @return T
     */
    private function comoSinExistencias(callable $escribir): mixed
    {
        try {
            return $escribir();
        } catch (UniqueConstraintViolationException $e) {
            throw $e;
        } catch (QueryException $e) {
            // Los rechazos de los triggers del kardex: saldo, lote vencido o la oferta sin fila de saldo.
            $sinFila = (string) $e->getCode() === '23503' && str_contains($e->getMessage(), 'tock missing');

            if ((string) $e->getCode() === '23514' || $sinFila) {
                throw new SinExistencias('No hay existencias suficientes para eso.', 0, $e);
            }

            throw $e;
        }
    }
}
