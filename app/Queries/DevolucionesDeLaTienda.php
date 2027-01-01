<?php

declare(strict_types=1);

namespace App\Queries;

use App\Services\Devoluciones\CuentaDeLaDevolucion;
use App\Services\Devoluciones\LoDevolvible;
use App\Services\Devoluciones\RegistroDeLaDevolucion;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Las devoluciones de la tienda, la más nueva primero; `pendientes` deja las que debe transferir.
class DevolucionesDeLaTienda
{
    public function __construct(private readonly LoDevolvible $devolvible) {}

    /** @return array{data: list<array<string, mixed>>, total: int, pagina: int, por_pagina: int} */
    public function listar(int $negocioId, bool $pendientes, int $pagina, int $porPagina): array
    {
        $base = DB::table('returns as r')->where('r.business_id', $negocioId)->whereIn('r.status', CuentaDeLaDevolucion::HECHAS)
            ->when($pendientes, fn ($q) => $q->whereExists($this->porTransferirDe()));

        $filas = (clone $base)->orderByDesc('r.id')->forPage($pagina, $porPagina)->get($this->columnas());
        // Cómo va cada una, con los reembolsos de toda la página en una consulta.
        $reembolsos = LoDevolvible::reembolsosDe($filas->map(fn ($r) => (int) $r->id)->all());

        return [
            'data' => $filas->map(fn ($r) => $this->ficha($r, $reembolsos->get((int) $r->id, collect())))->values()->all(),
            'total' => (clone $base)->count(),
            'pagina' => $pagina,
            'por_pagina' => $porPagina,
        ];
    }

    /** @return array<string, mixed>|null */
    public function una(int $negocioId, int $devolucionId): ?array
    {
        $r = DB::table('returns as r')->where('r.business_id', $negocioId)->where('r.id', $devolucionId)->first($this->columnas());

        return $r === null ? null : $this->ficha($r);
    }

    // El contador del Cierre del día: lo que el tendero aún le debe transferir a sus clientes.
    public function porTransferir(int $negocioId): int
    {
        return DB::table('returns as r')->where('r.business_id', $negocioId)->whereIn('r.status', CuentaDeLaDevolucion::HECHAS)
            ->whereExists($this->porTransferirDe())->count();
    }

    private function porTransferirDe(): Builder
    {
        return DB::table('payment_refunds as pr')->whereColumn('pr.return_id', 'r.id')->where('pr.status', 'pending')
            ->where('pr.provider_refund_id', 'like', RegistroDeLaDevolucion::POR_LA_TIENDA.'%')->selectRaw('1');
    }

    /** @return list<string> */
    private function columnas(): array
    {
        return ['r.id', 'r.sale_id', 'r.amount', 'r.destination', 'r.reason', 'r.status', 'r.created_at', 'r.resolved_at'];
    }

    /** @return array<string, mixed> */
    private function ficha(object $r, ?Collection $reembolsos = null): array
    {
        $comoVa = $reembolsos === null ? $this->devolvible->comoVa((int) $r->id, (string) $r->destination)
            : $this->devolvible->comoVaCon($reembolsos, (string) $r->destination);
        $monto = round((float) $r->amount, 2);

        return [
            'devolucion_id' => (int) $r->id,
            'venta_id' => (int) $r->sale_id,
            'monto' => $monto,
            'destino' => $r->destination,
            'motivo' => $r->reason,
            'estado' => $r->status === 'completed' ? 'hecha' : 'plata_en_camino',
            'como_va' => $comoVa,
            'texto' => LoDevolvible::texto($comoVa, $monto),
            'fecha' => Carbon::parse($r->created_at)->toIso8601String(),
            'resuelta' => $r->resolved_at !== null ? Carbon::parse($r->resolved_at)->toIso8601String() : null,
        ];
    }
}
