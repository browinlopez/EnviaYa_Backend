<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Comercial\Captacion;
use Illuminate\Console\Command;

class EmparejarCaptaciones extends Command
{
    protected $signature = 'comercial:emparejar';

    protected $description = 'Reconoce por celular a los captados que ya se registraron o compraron. Se puede repetir.';

    public function handle(Captacion $captacion): int
    {
        $this->info('Prospectos actualizados: '.$captacion->emparejar());

        return self::SUCCESS;
    }
}
