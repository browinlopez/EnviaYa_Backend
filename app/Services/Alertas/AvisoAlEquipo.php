<?php

declare(strict_types=1);

namespace App\Services\Alertas;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

// Un correo por revisión con lo nuevo, lo resuelto y lo que sigue; el recordatorio, una vez al día.
class AvisoAlEquipo
{
    public function __construct(private Repository $cache) {}

    /** @return 'alerta'|'recordatorio'|'resuelto'|null lo que se mandó */
    public function procesar(string $clave, ?Hallazgo $hallazgo): ?string
    {
        $decision = $this->decidir($clave, $hallazgo);

        if ($decision === null || $decision['tipo'] === 'sigue' || ! $this->enviarJuntos([$decision])) {
            return null;
        }

        return $decision['tipo'];
    }

    /** @return array{clave: string, tipo: string, titulo: string, hallazgo: ?Hallazgo, desde: int}|null qué toca, sin mandar nada todavía */
    public function decidir(string $clave, ?Hallazgo $hallazgo): ?array
    {
        $estado = $this->estado($clave);

        if ($hallazgo === null) {
            return $estado === null ? null
                : ['clave' => $clave, 'tipo' => 'resuelto', 'titulo' => $estado['titulo'], 'hallazgo' => null, 'desde' => (int) $estado['desde']];
        }

        $repetir = (int) config('alertas.repetir_cada_minutos');
        $tipo = match (true) {
            $estado === null => 'alerta',
            now()->getTimestamp() - (int) $estado['enviado'] >= $repetir * 60 => 'recordatorio',
            default => 'sigue',
        };

        return [
            'clave' => $clave,
            'tipo' => $tipo,
            'titulo' => $hallazgo->titulo,
            'hallazgo' => $hallazgo,
            'desde' => $estado === null ? now()->getTimestamp() : (int) $estado['desde'],
        ];
    }

    /** @param  list<array{clave: string, tipo: string, titulo: string, hallazgo: ?Hallazgo, desde: int}>  $decisiones si solo hay «sigue igual», no manda nada */
    public function enviarJuntos(array $decisiones): bool
    {
        $nuevas = array_filter($decisiones, fn ($d) => $d['tipo'] !== 'sigue');

        if ($nuevas === [] || ! $this->enviar($this->asunto($decisiones), $this->cuerpo($decisiones))) {
            return false;
        }

        foreach ($decisiones as $d) {
            if ($d['tipo'] === 'resuelto') {
                $this->cache->forget($this->llave($d['clave']));

                continue;
            }
            // Lo que sigue igual también se contó en este correo: su recordatorio vuelve a esperar un día.
            $this->cache->forever($this->llave($d['clave']), [
                'titulo' => $d['titulo'],
                'desde' => $d['desde'],
                'enviado' => now()->getTimestamp(),
            ]);
        }

        return true;
    }

    private function llave(string $clave): string
    {
        return 'alertas:estado:'.$clave;
    }

    /** @return array{titulo: string, desde: int, enviado: int}|null */
    private function estado(string $clave): ?array
    {
        $estado = $this->cache->get($this->llave($clave));

        return is_array($estado) ? $estado : null;
    }

    private function asunto(array $decisiones): string
    {
        if (count($decisiones) === 1) {
            $d = $decisiones[0];

            return ($d['tipo'] === 'resuelto' ? 'Resuelto: ' : 'Alerta: ').$d['titulo'];
        }

        $cuenta = fn (array $tipos) => count(array_filter($decisiones, fn ($d) => in_array($d['tipo'], $tipos, true)));
        $partes = array_filter([
            ($n = $cuenta(['alerta'])) ? "{$n} ".($n === 1 ? 'nueva' : 'nuevas') : null,
            ($n = $cuenta(['recordatorio', 'sigue'])) ? "{$n} ".($n === 1 ? 'sigue' : 'siguen') : null,
            ($n = $cuenta(['resuelto'])) ? "{$n} ".($n === 1 ? 'resuelta' : 'resueltas') : null,
        ]);

        return 'Estado de la operación: '.implode(' · ', $partes);
    }

    private function cuerpo(array $decisiones): string
    {
        $grupo = fn (array $tipos) => array_values(array_filter($decisiones, fn ($d) => in_array($d['tipo'], $tipos, true)));
        $texto = '';

        foreach ([
            'NUEVO' => $grupo(['alerta']),
            'SIGUE IGUAL' => $grupo(['recordatorio', 'sigue']),
        ] as $titulo => $lista) {
            foreach ($lista as $i => $d) {
                $texto .= ($i === 0 ? "== {$titulo} ==\n\n" : '')
                    .'• '.ucfirst($d['titulo'])."\n"
                    ."Qué pasó\n{$d['hallazgo']->quePaso}\n\n"
                    ."Qué revisar\n{$d['hallazgo']->queRevisar}\n\n"
                    .'Detectado desde: '.$this->hora($d['desde'])."\n\n";
            }
        }

        foreach ($grupo(['resuelto']) as $i => $d) {
            $minutos = (int) round((now()->getTimestamp() - $d['desde']) / 60);
            $texto .= ($i === 0 ? "== RESUELTO ==\n\n" : '')
                .'• Ya está bien: '.$d['titulo']."\n"
                .'Empezó: '.$this->hora($d['desde'])."\n"
                .'Resuelto: '.$this->hora(now()->getTimestamp())." (unos {$minutos} minutos)\n\n";
        }

        $horas = intdiv((int) config('alertas.repetir_cada_minutos'), 60);

        return $texto
            .'Servidor: '.config('app.url').' ('.config('app.env').")\n\n"
            ."Llega un correo cuando algo empieza o se arregla. Lo que siga igual se recuerda cada {$horas} horas, todo junto en un solo correo.\n";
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

    private function hora(int $ts): string
    {
        return Carbon::createFromTimestamp($ts)->timezone('America/Bogota')->format('Y-m-d H:i').' (hora de Colombia)';
    }
}
