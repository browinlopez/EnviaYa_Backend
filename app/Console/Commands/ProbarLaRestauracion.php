<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Respaldos\PruebaDeRestauracion;
use App\Support\Alertas\Latido;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class ProbarLaRestauracion extends Command
{
    protected $signature = 'respaldos:probar-restauracion
        {--archivo= : Un zip de copia local en vez de la última del destino}
        {--sin-correo : Solo imprime el resultado}';

    protected $description = 'Restaura la última copia en una base desechable, la revisa, la borra y avisa al equipo';

    public function handle(PruebaDeRestauracion $prueba): int
    {
        $archivo = $this->option('archivo');
        $resultado = $prueba->correr(is_string($archivo) && $archivo !== '' ? $archivo : null);

        foreach ($resultado['informe'] as $linea) {
            $this->line($linea);
        }

        if ($resultado['ok']) {
            Latido::marcar('prueba-de-restauracion');
        }

        if (! $this->option('sin-correo')) {
            $this->avisar($resultado['ok'], $resultado['informe']);
        }

        return $resultado['ok'] ? self::SUCCESS : self::FAILURE;
    }

    /** @param  list<string>  $informe */
    private function avisar(bool $ok, array $informe): void
    {
        $destinos = (array) config('alertas.correo');

        if ($destinos === []) {
            Log::error('ALERTAS_CORREO está vacío: el resultado de la prueba de restauración no le llega a nadie.');

            return;
        }

        $asunto = '['.config('app.name').'] Prueba de restauración: '.($ok ? 'bien' : 'FALLÓ');
        $cuerpo = ($ok
            ? "La última copia se restauró en una base desechable, pasó las revisiones y se borró.\n\n"
            : 'La última copia NO se pudo restaurar o no pasó las revisiones. Hasta arreglarlo no hay garantía de '
                ."poder recuperar la base. Ver docs/RESTAURAR-LA-BASE.md.\n\n")
            .implode("\n", $informe)."\n\nServidor: ".config('app.url').' ('.config('app.env').")\n";

        try {
            Mail::raw($cuerpo, fn ($m) => $m->to($destinos)->subject($asunto));
        } catch (Throwable $e) {
            Log::error('No se pudo enviar el resultado de la prueba de restauración', ['error' => $e->getMessage()]);
        }
    }
}
