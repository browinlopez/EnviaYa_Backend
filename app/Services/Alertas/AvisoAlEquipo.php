<?php

declare(strict_types=1);

namespace App\Services\Alertas;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class AvisoAlEquipo
{
    public function __construct(private Repository $cache) {}

    /** @return 'alerta'|'recordatorio'|'resuelto'|null lo que se mandó */
    public function procesar(string $clave, ?Hallazgo $hallazgo): ?string
    {
        $llave = 'alertas:estado:'.$clave;
        $estado = $this->cache->get($llave);
        $estado = is_array($estado) ? $estado : null;

        if ($hallazgo === null) {
            if ($estado === null) {
                return null;
            }

            if (! $this->enviar('Resuelto: '.$estado['titulo'], $this->cuerpoResuelto($estado))) {
                return null;
            }

            $this->cache->forget($llave);

            return 'resuelto';
        }

        $repetir = (int) config('alertas.repetir_cada_minutos');

        if ($estado !== null && now()->getTimestamp() - (int) $estado['enviado'] < $repetir * 60) {
            return null;
        }

        $desde = $estado === null ? now()->getTimestamp() : (int) $estado['desde'];

        if (! $this->enviar('Alerta: '.$hallazgo->titulo, $this->cuerpoAlerta($hallazgo, $desde))) {
            return null;
        }

        $this->cache->forever($llave, [
            'titulo' => $hallazgo->titulo,
            'desde' => $desde,
            'enviado' => now()->getTimestamp(),
        ]);

        return $estado === null ? 'alerta' : 'recordatorio';
    }

    private function enviar(string $asunto, string $cuerpo): bool
    {
        $destinos = (array) config('alertas.correo');

        Log::warning('Alerta de la operación: '.$asunto);

        if ($destinos === []) {
            Log::error('ALERTAS_CORREO está vacío: la alerta no le llega a nadie.', ['asunto' => $asunto]);

            return false;
        }

        try {
            // Sin cola a propósito: una de las alertas es justamente que la cola no avanza.
            Mail::raw($cuerpo, function ($m) use ($destinos, $asunto) {
                $m->to($destinos)->subject('['.config('app.name').'] '.$asunto);
            });

            return true;
        } catch (Throwable $e) {
            Log::error('No se pudo enviar la alerta', ['asunto' => $asunto, 'error' => $e->getMessage()]);

            return false;
        }
    }

    private function cuerpoAlerta(Hallazgo $h, int $desde): string
    {
        return "Qué pasó\n{$h->quePaso}\n\n"
            ."Qué revisar\n{$h->queRevisar}\n\n"
            .'Detectado desde: '.$this->hora($desde)."\n"
            .'Servidor: '.config('app.url').' ('.config('app.env').")\n\n"
            ."Mientras siga igual este aviso se repite cada hora; cuando se arregle llega uno de «Resuelto».\n";
    }

    /** @param  array{titulo: string, desde: int, enviado: int}  $estado */
    private function cuerpoResuelto(array $estado): string
    {
        $minutos = (int) round((now()->getTimestamp() - (int) $estado['desde']) / 60);

        return "Ya está bien: {$estado['titulo']}.\n\n"
            .'Empezó: '.$this->hora((int) $estado['desde'])."\n"
            .'Resuelto: '.$this->hora(now()->getTimestamp())." (unos {$minutos} minutos)\n"
            .'Servidor: '.config('app.url').' ('.config('app.env').")\n";
    }

    private function hora(int $ts): string
    {
        return Carbon::createFromTimestamp($ts)->timezone('America/Bogota')->format('Y-m-d H:i').' (hora de Colombia)';
    }
}
