<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// ADR-008 §3: los avisos leídos de más de 90 días se borran; los no leídos y los chats no se tocan.
class PodarAvisos extends Command
{
    protected $signature = 'avisos:podar
        {--dias=90 : Cuánto se conserva un aviso ya leído}
        {--tanda=1000 : Cuántas filas por vuelta}
        {--seco : Dice cuántos borraría, sin borrar nada}';

    protected $description = 'Borra los avisos de la campana ya leídos que pasan del plazo';

    public function handle(): int
    {
        $dias = max(1, (int) $this->option('dias'));
        $tanda = max(100, (int) $this->option('tanda'));
        $corte = now()->subDays($dias);
        $viejos = fn (): Builder => DB::table('notifications')
            ->where('is_read', true)
            ->where('notified_at', '<', $corte);

        $total = $viejos()->count();

        // La marca dice que el programador pasó, aunque no haya nada que borrar; en seco no se escribe.
        if (! $this->option('seco')) {
            DB::table('platform_settings')->updateOrInsert(
                ['key' => 'operacion.ultima_poda_avisos'],
                ['value' => now()->toDateTimeString(), 'updated_at' => now(), 'created_at' => now()],
            );
        }

        $this->line('  <fg=gray>Avisos leídos anteriores al</>  '.$corte->format('Y-m-d').': '.number_format($total, 0, ',', '.'));

        if ($total === 0 || $this->option('seco')) {
            $this->info($total === 0 ? '  No hay nada que podar.' : '  En seco: no se borró nada.');

            return self::SUCCESS;
        }

        $borrados = 0;

        do {
            $n = $viejos()->limit($tanda)->delete();
            $borrados += $n;
        } while ($n > 0);

        $this->info('  Borrados '.number_format($borrados, 0, ',', '.').' avisos.');

        return self::SUCCESS;
    }
}
