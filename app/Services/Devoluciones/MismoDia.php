<?php

declare(strict_types=1);

namespace App\Services\Devoluciones;

use App\Exceptions\DevolucionNoPermitida;
use App\Models\Order\OrdersSales;
use App\Queries\VentasDelNegocio;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

// Decisión del dueño (2026-12-28): se devuelve o cambia solo el día de la venta, antes del Cierre.
class MismoDia
{
    public const MENSAJE = 'Solo se puede devolver o cambiar el mismo día, antes de cerrar el día.';

    public function porQueNo(OrdersSales $venta): ?string
    {
        $creada = $this->diasDeLaPlata([(int) $venta->id])[(int) $venta->id]
            ?? CarbonImmutable::parse($venta->created_at)->setTimezone((string) config('app.timezone'));

        return $this->sePuede($creada, $this->ultimoCierre((int) $venta->business_id, $creada))
            ? null : self::MENSAJE;
    }

    public function exigir(OrdersSales $venta): void
    {
        $motivo = $this->porQueNo($venta);
        if ($motivo !== null) {
            throw new DevolucionNoPermitida($motivo);
        }
    }

    // Para una lista: el último cierre de hoy se consulta una vez y no venta por venta.
    public function sePuede(CarbonImmutable $creada, ?CarbonImmutable $cierreDeHoy): bool
    {
        $creada = $creada->setTimezone((string) config('app.timezone'));

        // Lo vendido después de un cierre aún no está en ninguno: ese sí se puede devolver.
        return $creada->isSameDay(CarbonImmutable::now()) && ($cierreDeHoy === null || $cierreDeHoy <= $creada);
    }

    // El día en que la venta cuenta en la plata: el programado, el suyo; lo demás, cuando se pidió.
    /**
     * @param  list<int>  $ids
     * @return array<int, CarbonImmutable>
     */
    public function diasDeLaPlata(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('sales')->whereIn('id', $ids)
            ->selectRaw('id, '.VentasDelNegocio::DIA_DE_LA_PLATA_SQL.' as dia')->get()
            ->mapWithKeys(fn ($v) => [(int) $v->id => CarbonImmutable::parse($v->dia)])->all();
    }

    public function ultimoCierre(int $negocioId, ?CarbonImmutable $dia = null): ?CarbonImmutable
    {
        $dia ??= CarbonImmutable::now();
        $cerrado = DB::table('cash_day_closings')->where('business_id', $negocioId)
            ->where('day', $dia->setTimezone((string) config('app.timezone'))->toDateString())->max('closed_at');

        return $cerrado === null ? null : CarbonImmutable::parse($cerrado);
    }
}
