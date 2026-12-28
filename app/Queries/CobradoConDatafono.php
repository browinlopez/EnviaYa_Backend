<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Payment\BoldTerminal;
use App\Models\Payment\Payment;
use App\Services\PagoEnLinea;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Lo que pasó por cada datáfono en el día: lo del Mostrador aparte del de los domiciliarios.
final class CobradoConDatafono
{
    /** @return array{mostrador: array<string, mixed>, domiciliarios: array<string, mixed>} */
    public static function delDia(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): array
    {
        // Las mismas ventas que cuenta el Cierre: así estas cifras caben en «Con QR o datáfono».
        $mostrador = self::filas(VentasDelNegocio::delMostrador($negocio, $desde, $hasta));
        $pedidos = self::filas(VentasDelNegocio::pedidosDeLaApp($negocio, $desde, $hasta)->withoutEagerLoads()->toBase());
        $nombres = self::nombres($mostrador->concat($pedidos));

        return [
            'mostrador' => ['total' => round((float) $mostrador->sum('monto'), 2), 'ventas' => $mostrador->count(),
                'datafonos' => self::porDatafono($mostrador, $nombres, 'ventas')],
            'domiciliarios' => ['total' => round((float) $pedidos->sum('monto'), 2), 'pedidos' => $pedidos->count(),
                'datafonos' => self::porDatafono($pedidos, $nombres, 'pedidos')],
        ];
    }

    /** @return Collection<int, object{id: int, monto: float, datafono_id: int|null, datafono_name: string|null}&\stdClass> */
    private static function filas(Builder $ventas): Collection
    {
        return $ventas->join('payments as pdt', 'pdt.id', '=', DB::raw(Payment::vigenteSql('sales.id')))
            ->leftJoin('payment_intents as idt', 'idt.id', '=', 'pdt.payment_intent_id')
            ->where('pdt.payment_method_id', PagoEnLinea::DATAFONO)
            ->get(['sales.id', 'pdt.amount',
                // El cobro guarda en su intento con qué datáfono se hizo.
                DB::raw("idt.payload->'datafono'->>'id' as datafono_id"),
                DB::raw("idt.payload->'datafono'->>'name' as datafono_name")])
            ->map(fn ($f) => (object) ['id' => (int) $f->id, 'monto' => (float) $f->amount,
                'datafono_id' => is_numeric($f->datafono_id) ? (int) $f->datafono_id : null,
                'datafono_name' => $f->datafono_name !== null ? (string) $f->datafono_name : null]);
    }

    // El nombre de hoy, aunque se haya renombrado o quitado después: así lo reconoce la tienda.
    /**
     * @param  Collection<int, object{id: int, monto: float, datafono_id: int|null, datafono_name: string|null}&\stdClass>  $filas
     * @return array<int, string>
     */
    private static function nombres(Collection $filas): array
    {
        $ids = $filas->pluck('datafono_id')->filter()->unique()->values()->all();

        return $ids === [] ? [] : BoldTerminal::withTrashed()->whereIn('id', $ids)->get()
            ->mapWithKeys(fn (BoldTerminal $d) => [(int) $d->id => $d->nombre()])->all();
    }

    /**
     * @param  Collection<int, object{id: int, monto: float, datafono_id: int|null, datafono_name: string|null}&\stdClass>  $filas
     * @param  array<int, string>  $nombres
     * @return list<array<string, mixed>>
     */
    private static function porDatafono(Collection $filas, array $nombres, string $cuantas): array
    {
        return $filas->groupBy(fn ($f) => (string) ($f->datafono_id ?? ''))
            ->map(function (Collection $de) use ($nombres, $cuantas) {
                $id = $de->first()->datafono_id;

                return ['id' => $id, 'name' => ($id !== null ? ($nombres[$id] ?? null) : null) ?? $de->first()->datafono_name ?? 'Datáfono',
                    'total' => round((float) $de->sum('monto'), 2), $cuantas => $de->count()];
            })
            ->sortByDesc('total')->values()->all();
    }
}
