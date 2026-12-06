<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\CuadreConBold;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

// ADR-009 hecho 42: cada madrugada se cuadra el día anterior con Bold y se avisa si algo no cuadra.
class CuadrarConBold extends Command
{
    protected $signature = 'pagos:cuadrar-bold {--fecha= : Día a cuadrar (AAAA-MM-DD); por defecto, ayer}';

    protected $description = 'Compara los cobros y devoluciones del día con lo que dice Bold y guarda las diferencias';

    public function handle(CuadreConBold $cuadre): int
    {
        $dia = $this->option('fecha')
            ? Carbon::parse((string) $this->option('fecha'), 'America/Bogota')
            : Carbon::now('America/Bogota')->subDay();
        $r = $cuadre->cuadrar($dia);

        $this->info(sprintf('  Cuadre del %s: %d cuadrados, %d diferencias, %d por revisar',
            $dia->toDateString(), $r['cuadrados'], $r['diferencias'], $r['pendientes']));

        if ($r['pendientes'] > 0) {
            $this->avisar($dia->toDateString(), $r);
        }

        return self::SUCCESS;
    }

    /** @param array{id: int, cuadrados: int, diferencias: int, pendientes: int} $r */
    private function avisar(string $fecha, array $r): void
    {
        // El buzón de alertas del equipo (`ALERTAS_CORREO`); sin él, el de los avisos de la copia.
        $destinos = config('alertas.correo') ?: [(string) config('backup.notifications.mail.to')];
        $renglones = DB::table('reconciliation_items')->where('reconciliation_id', $r['id'])
            ->where('status', '<>', 'matched')->whereNull('resolved_at')->orderBy('id')->limit(30)
            ->get(['external_reference', 'kind', 'expected_amount', 'actual_amount', 'notes']);

        $cuerpo = "El cuadre con Bold del {$fecha} tiene {$r['pendientes']} diferencia(s) por revisar.\n\n"
            .$renglones->map(fn ($x) => sprintf('  · %s — %s (nuestro: %s, Bold: %s) %s', $x->external_reference,
                $x->kind, $x->expected_amount ?? '—', $x->actual_amount ?? '—', $x->notes))->implode("\n")
            ."\n\nSe resuelven en el panel, en Pagos → «Cuadre con Bold».\n";

        try {
            foreach (array_filter($destinos) as $correo) {
                Mail::raw($cuerpo, fn ($m) => $m->to($correo)
                    ->subject('['.config('app.name')."] El cuadre con Bold del {$fecha} tiene diferencias"));
            }
        } catch (\Throwable $e) {
            // Que no salga el correo no borra el cuadre: queda guardado y visible en el panel.
            Log::error('No se pudo avisar del cuadre con Bold', ['fecha' => $fecha, 'error' => $e->getMessage()]);
        }
    }
}
