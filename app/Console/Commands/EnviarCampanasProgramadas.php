<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Marketing\PushCampaign;
use App\Services\Push\EnvioDeCampana;
use App\Services\Push\TransportePush;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class EnviarCampanasProgramadas extends Command
{
    protected $signature = 'push:enviar-programadas';

    protected $description = 'Envía las notificaciones masivas cuya hora programada ya llegó';

    public function handle(EnvioDeCampana $envio, TransportePush $transporte): int
    {
        $ids = PushCampaign::query()->porEnviar()->orderBy('scheduled_at')->pluck('id');

        // Sin proveedor se quemaría sin entregar nada: queda programada y se puede enviar después.
        if ($ids->isNotEmpty() && ! $transporte->configurado()) {
            Log::warning('Hay campañas push a su hora y no hay transporte configurado', ['ids' => $ids->all()]);

            return self::SUCCESS;
        }

        foreach ($ids as $id) {
            try {
                $r = $envio->enviar((int) $id, soloSiLeToca: true);

                if ($r !== null) {
                    $this->info("Campaña {$id}: {$r['recipients']} personas, {$r['devices']} teléfonos.");
                }
            } catch (\Throwable $e) {
                // Una campaña rota no puede dejar sin salir a las demás.
                report($e);
            }
        }

        return self::SUCCESS;
    }
}
