<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Operacion\Pqrs;
use App\Models\Operacion\PqrsNote;
use App\Services\Ajustes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// Un caso resuelto que nadie volvió a tocar se cierra solo: el equipo no tiene que volver a abrirlo.
class CerrarPqrsResueltos extends Command
{
    protected $signature = 'pqrs:cerrar-resueltos
        {--seco : Dice cuántos cerraría, sin cerrar nada}';

    protected $description = 'Cierra los PQRS resueltos que pasan los días del ajuste sin seguimiento nuevo';

    public function handle(): int
    {
        $dias = max(1, (int) Ajustes::valor('soporte.dias_para_cerrar_pqrs'));

        // El cliente no escribe directo en el caso: su respuesta llega como seguimiento del equipo.
        $casos = Pqrs::query()
            ->where('status', Pqrs::RESUELTO)
            ->whereNotNull('resolved_at')
            ->where('resolved_at', '<=', now()->subDays($dias))
            ->whereNotExists(fn ($q) => $q->from('support_request_notes as n')
                ->whereColumn('n.support_request_id', 'support_requests.id')
                ->whereColumn('n.created_at', '>', 'support_requests.resolved_at')
                ->selectRaw('1'))
            ->orderBy('id')
            ->get();

        if ($this->option('seco')) {
            $this->info("  En seco: se cerrarían {$casos->count()} caso(s).");

            return self::SUCCESS;
        }

        $nota = $dias === 1
            ? 'Se cerró sola: 1 día sin respuesta del cliente.'
            : "Se cerró sola: {$dias} días sin respuesta del cliente.";

        foreach ($casos as $caso) {
            DB::transaction(function () use ($caso, $nota) {
                $caso->forceFill(['state' => Pqrs::CERRADO])->save();
                PqrsNote::create(['pqrs_id' => $caso->getKey(), 'user_id' => null, 'note' => $nota, 'is_internal' => true]);
            });
        }

        $this->info("  Cerrados {$casos->count()} caso(s).");

        return self::SUCCESS;
    }
}
