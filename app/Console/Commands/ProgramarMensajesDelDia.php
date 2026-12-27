<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Push\MensajesDeTodosLosDias;
use Illuminate\Console\Command;

class ProgramarMensajesDelDia extends Command
{
    protected $signature = 'push:mensajes-del-dia';

    protected $description = 'Deja programado el mensaje de la mañana, del almuerzo o de la tarde cuando llega su hora';

    public function handle(MensajesDeTodosLosDias $mensajes): int
    {
        foreach ($mensajes->programarLosQueTocan() as $id) {
            $this->info("Mensaje del día programado en la campaña {$id}.");
        }

        return self::SUCCESS;
    }
}
