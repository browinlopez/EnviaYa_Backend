<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Operacion\LandingRequest;
use App\Models\User;
use App\Services\Identidad\BajaDeLaCuenta;
use Illuminate\Console\Command;

// Cumple lo que promete /eliminar-cuenta: quien atiende verifica a la persona y elige la cuenta.
class EliminarCuenta extends Command
{
    protected $signature = 'cuenta:eliminar
        {usuario : Id de la cuenta}
        {--solicitud= : Radicado de la web (SOL-2026-00001); queda atendido}
        {--seco : Dice qué cuenta es y si se puede, sin tocar nada}
        {--si : No pregunta antes de borrar}';

    protected $description = 'Elimina los datos personales de una cuenta que lo pidió; no se puede deshacer';

    public function handle(BajaDeLaCuenta $baja): int
    {
        $usuario = User::find((int) $this->argument('usuario'));

        if (! $usuario || $usuario->email === "eliminada-{$usuario->getKey()}@vecipaya.invalid") {
            return $this->rechazar('La cuenta no existe o ya se eliminó.');
        }
        if ($usuario->area_id !== null) {
            return $this->rechazar('Es una cuenta del equipo: se retira desde el panel.');
        }
        if (($n = $baja->pedidosSinTerminar((int) $usuario->getKey())) > 0) {
            return $this->rechazar("Tiene {$n} pedidos sin terminar: se elimina cuando cierren.");
        }

        $solicitud = null;
        if ($radicado = $this->option('solicitud')) {
            $solicitud = LandingRequest::where('code', $radicado)->first();
            if ($solicitud?->type !== 'eliminacion' || $solicitud->state >= LandingRequest::ATENDIDA) {
                return $this->rechazar('Ese radicado no es una eliminación pendiente.');
            }
        }

        $this->line("  Cuenta {$usuario->getKey()}: {$usuario->name} · {$usuario->email}");

        if ($this->option('seco')) {
            $this->warn('  En seco: no se tocó nada.');

            return self::SUCCESS;
        }
        if (! $this->option('si') && ! $this->confirm('¿Eliminarla? No se puede deshacer.')) {
            return self::FAILURE;
        }

        $baja->anonimizar($usuario);
        $solicitud?->forceFill([
            'state' => LandingRequest::ATENDIDA, 'handled_at' => now(), 'resolution' => 'Cuenta eliminada.',
        ])->save();
        $this->info('  Cuenta eliminada. Falta confirmárselo por escrito a la persona.');

        return self::SUCCESS;
    }

    private function rechazar(string $motivo): int
    {
        $this->error("  {$motivo}");

        return self::FAILURE;
    }
}
