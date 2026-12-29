<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// Ley 1581: al año se borra quién era el visitante; quedan hora, apartamento y pedidos (ADR-008).
class AnonimizarVisitantes extends Command
{
    /** Lo que identifica a la persona en la entrada; la clase, la empresa y las horas se quedan. */
    public const DATOS_DE_LA_ENTRADA = [
        'visitor_name', 'visitor_document', 'visitor_phone', 'vehicle_plate', 'authorized_by', 'notes',
    ];

    // La solicitud exige un nombre: se deja esta marca en vez del de la persona.
    public const SIN_NOMBRE = 'Anonimizado';

    protected $signature = 'visitantes:anonimizar
        {--dias=365 : Cuánto se conserva}
        {--dias-sin-entrar=30 : Cuánto se conserva el registro de quien nunca llegó}
        {--seco : Dice cuántas anonimizaría, sin tocar nada}';

    protected $description = 'Borra los datos personales de los visitantes de portería de más de un año';

    public function handle(): int
    {
        $corte = now()->subDays(max(1, (int) $this->option('dias')));

        $entradas = DB::table('complex_entries')->where('created_at', '<', $corte)
            ->where(function ($q) {
                foreach (self::DATOS_DE_LA_ENTRADA as $columna) {
                    $q->orWhereNotNull($columna);
                }
            });
        $solicitudes = DB::table('complex_entry_requests')->where('created_at', '<', $corte)
            ->where('visitor_name', '<>', self::SIN_NOMBRE);

        // Quien se registró y nunca entró no dejó nada que demostrar: se olvida mucho antes.
        $registros = DB::table('complex_visit_registrations as r')->whereNull('r.anonymized_at')
            ->whereExists(fn ($q) => $q->from('complex_visit_invitations as i')->whereColumn('i.id', 'r.invitation_id')
                ->where(fn ($d) => $d->where('i.visit_date', '<', $corte->toDateString())
                    ->orWhere(fn ($n) => $n
                        ->where('i.visit_date', '<', now()->subDays(max(1, (int) $this->option('dias-sin-entrar')))->toDateString())
                        ->whereNotExists(fn ($e) => $e->from('complex_entries as x')->whereColumn('x.visit_registration_id', 'r.id')))));

        $this->line('  Registros por anonimizar    '.(clone $registros)->count());
        $this->line('  Entradas por anonimizar     '.(clone $entradas)->count());
        $this->line('  Solicitudes por anonimizar  '.(clone $solicitudes)->count());

        if ($this->option('seco')) {
            $this->warn('  En seco: no se tocó nada.');

            return self::SUCCESS;
        }

        // La marca dice que el programador pasó, aunque no hubiera nada que borrar.
        DB::table('platform_settings')->updateOrInsert(
            ['key' => 'operacion.ultima_anonimizacion_visitantes'],
            ['value' => now()->toDateTimeString(), 'updated_at' => now(), 'created_at' => now()],
        );

        $n = $entradas->update(array_fill_keys(self::DATOS_DE_LA_ENTRADA, null));
        $m = $solicitudes->update(['visitor_name' => self::SIN_NOMBRE]);

        $r = $registros->update([
            'name' => null, 'document' => null, 'phone' => null, 'plate' => null, 'anonymized_at' => now(), 'updated_at' => now(),
        ]);

        $this->info("  Anonimizadas {$n} entradas, {$m} solicitudes y {$r} registros de visita.");

        return self::SUCCESS;
    }
}
