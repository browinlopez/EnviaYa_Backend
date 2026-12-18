<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Alertas\AvisoAlEquipo;
use App\Services\Alertas\Hallazgo;
use App\Services\Alertas\RevisionesDeLaOperacion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class RevisarLaOperacion extends Command
{
    protected $signature = 'alertas:revisar';

    protected $description = 'Revisa errores, colas, Bold, respaldos y tareas programadas y avisa al equipo';

    public function handle(RevisionesDeLaOperacion $revisiones): int
    {
        // Con la base caída la caché compartida tampoco sirve: el estado de esta alerta va a disco.
        $base = new AvisoAlEquipo(Cache::store('file'));

        try {
            DB::select('select 1');
        } catch (Throwable $e) {
            $base->procesar('base', new Hallazgo(
                'la base de datos no responde',
                'El servidor no pudo consultar la base de datos: '.mb_substr($e->getMessage(), 0, 300),
                'Que el servicio de la base esté arriba, el disco del servidor y las credenciales DB_* del entorno.',
            ));
            $this->error('  La base de datos no responde.');

            return self::FAILURE;
        }

        $base->procesar('base', null);
        $aviso = new AvisoAlEquipo(Cache::store());
        $problemas = 0;
        $decisiones = [];

        foreach ($revisiones->todas() as $clave => $revisar) {
            try {
                $hallazgo = $revisar();
            } catch (Throwable $e) {
                Log::error('No se pudo revisar '.$clave, ['error' => $e->getMessage()]);
                $this->warn("  {$clave}: no se pudo revisar ({$e->getMessage()})");

                continue;
            }

            $decision = $aviso->decidir($clave, $hallazgo);
            if ($decision !== null) {
                $decisiones[] = $decision;
            }
            $problemas += $hallazgo === null ? 0 : 1;
            $this->line(sprintf('  %-40s %s%s', $clave, $hallazgo === null ? 'bien' : 'MAL: '.$hallazgo->titulo,
                $decision === null || $decision['tipo'] === 'sigue' ? '' : " ({$decision['tipo']})"));
        }

        // Todo lo de esta vuelta en un solo correo, y solo si algo empezó, se arregló o toca recordarlo.
        if ($aviso->enviarJuntos($decisiones)) {
            $this->line('  Correo enviado al equipo.');
        }

        return $problemas === 0 ? self::SUCCESS : self::FAILURE;
    }
}
