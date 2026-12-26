<?php

declare(strict_types=1);

namespace App\Services\Comercial;

use App\Models\Marketing\Promoter;
use App\Models\Marketing\PromoterPayout;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Dos manos: la gerencia comercial genera el corte y otra persona lo paga; cada descarga va en uno.
class PagosDeImpulsadores
{
    /** @return Collection<int, array{promoter_id: int, nombre: string, codigo: string, descargas: int, total: int, datos_de_pago_completos: bool}> sin cortar en el periodo */
    public function pendientes(CarbonInterface $desde, CarbonInterface $hasta): Collection
    {
        $sinCortar = DB::table('promoter_downloads')->whereNull('payout_id')->whereBetween('created_at', [$desde, $hasta])
            ->groupBy('promoter_id')->selectRaw('promoter_id, count(*) as descargas, coalesce(sum(amount), 0) as total')
            ->get()->keyBy('promoter_id');

        return Promoter::whereIn('id', $sinCortar->keys())->orderBy('name')->get()
            ->map(fn (Promoter $p) => [
                'promoter_id' => $p->id,
                'nombre' => $p->name,
                'codigo' => $p->code,
                'descargas' => (int) $sinCortar[$p->id]->descargas,
                'total' => (int) $sinCortar[$p->id]->total,
                'datos_de_pago_completos' => $this->datosCompletos($p),
            ])->values();
    }

    /**
     * @param  list<int>|null  $impulsadores  null = todos los que tengan algo sin cortar
     * @return array{creados: list<int>, omitidos: list<array{promoter_id: int, nombre: string, motivo: string}>}
     */
    public function generar(CarbonInterface $desde, CarbonInterface $hasta, ?array $impulsadores, User $autor): array
    {
        $creados = [];
        $omitidos = [];

        foreach ($this->pendientes($desde, $hasta) as $fila) {
            if ($impulsadores !== null && ! in_array($fila['promoter_id'], $impulsadores, true)) {
                continue;
            }
            $p = Promoter::findOrFail($fila['promoter_id']);

            if (! $this->datosCompletos($p)) {
                $omitidos[] = ['promoter_id' => $p->id, 'nombre' => $p->name, 'motivo' => 'Le faltan el documento o la cuenta de pago.'];

                continue;
            }

            $id = DB::transaction(function () use ($p, $desde, $hasta, $autor) {
                // FOR UPDATE: si otro corte se adelantó, esas filas ya no salen y no se pagan dos veces.
                $ids = DB::table('promoter_downloads')->where('promoter_id', $p->id)->whereNull('payout_id')
                    ->whereBetween('created_at', [$desde, $hasta])->lockForUpdate()->pluck('id');

                if ($ids->isEmpty()) {
                    return null;
                }

                $corte = PromoterPayout::create([
                    'promoter_id' => $p->id,
                    'period_from' => $desde->toDateString(),
                    'period_to' => $hasta->toDateString(),
                    'downloads_count' => $ids->count(),
                    'total' => (int) DB::table('promoter_downloads')->whereIn('id', $ids)->sum('amount'),
                    'status' => 'pendiente',
                    'document_type' => $p->document_type,
                    'document_number' => $p->document_number,
                    'payout_method' => $p->payout_method,
                    'payout_bank' => $p->payout_bank,
                    'payout_account_type' => $p->payout_account_type,
                    'payout_account' => $p->payout_account,
                    'created_by' => $autor->getKey(),
                ]);
                DB::table('promoter_downloads')->whereIn('id', $ids)->update(['payout_id' => $corte->id]);

                return $corte->id;
            });

            if ($id !== null) {
                $creados[] = $id;
            }
        }

        return ['creados' => $creados, 'omitidos' => $omitidos];
    }

    public function pagar(int $id, ?string $referencia, User $autor): PromoterPayout
    {
        return DB::transaction(function () use ($id, $referencia, $autor) {
            $corte = PromoterPayout::lockForUpdate()->findOrFail($id);
            $this->exigirPendiente($corte);

            if ((int) $corte->created_by === (int) $autor->getKey()) {
                abort(403, 'Quien genera el corte no lo puede pagar: lo paga otra persona.');
            }

            $corte->forceFill([
                'status' => 'pagado', 'paid_by' => $autor->getKey(), 'paid_at' => now(), 'payment_reference' => $referencia,
            ])->save();

            return $corte;
        });
    }

    // Anular devuelve sus descargas a lo pendiente; un corte pagado ya salió de la cuenta y no se toca.
    public function anular(int $id, User $autor): PromoterPayout
    {
        return DB::transaction(function () use ($id, $autor) {
            $corte = PromoterPayout::lockForUpdate()->findOrFail($id);
            $this->exigirPendiente($corte);

            DB::table('promoter_downloads')->where('payout_id', $corte->id)->update(['payout_id' => null]);
            $corte->forceFill(['status' => 'anulado', 'cancelled_by' => $autor->getKey(), 'cancelled_at' => now()])->save();

            return $corte;
        });
    }

    private function exigirPendiente(PromoterPayout $corte): void
    {
        if ($corte->status !== 'pendiente') {
            throw ValidationException::withMessages(['status' => "Ese corte ya está {$corte->status}."]);
        }
    }

    // Lo del impulsador que mira desde el celular: sus cortes y lo ganado que aún no entra en uno.
    /** @return array<string, mixed> */
    public function delImpulsador(Promoter $p): array
    {
        $porCobrar = DB::table('promoter_downloads')->where('promoter_id', $p->id)->whereNull('payout_id')
            ->selectRaw('count(*) as descargas, coalesce(sum(amount), 0) as total')->first();
        $cortes = DB::table('promoter_payouts')->where('promoter_id', $p->id)->orderByDesc('id')->limit(24)
            ->get(['id', 'period_from', 'period_to', 'downloads_count', 'total', 'status', 'paid_at', 'payment_reference', 'created_at']);

        return [
            'por_cobrar' => ['descargas' => (int) ($porCobrar->descargas ?? 0), 'total' => (int) ($porCobrar->total ?? 0)],
            'por_pagar' => (int) $cortes->where('status', 'pendiente')->sum('total'),
            'pagado' => (int) DB::table('promoter_payouts')->where('promoter_id', $p->id)->where('status', 'pagado')->sum('total'),
            // Sin documento o cuenta no se le genera el corte: que lo sepa y lo pida.
            'datos_de_pago_completos' => $this->datosCompletos($p),
            'cortes' => $cortes,
        ];
    }

    private function datosCompletos(Promoter $p): bool
    {
        return $p->document_number !== null && $p->payout_account !== null;
    }
}
