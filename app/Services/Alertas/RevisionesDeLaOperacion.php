<?php

declare(strict_types=1);

namespace App\Services\Alertas;

use App\Services\BoldService;
use App\Services\Pagos\SaludDelAvisoDeBold;
use App\Support\Alertas\ContadorDeErrores;
use App\Support\Alertas\Latido;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class RevisionesDeLaOperacion
{
    public function __construct(private BoldService $bold) {}

    /** @return array<string, Closure(): (Hallazgo|null)> una por alerta, para que un fallo no tape al resto */
    public function todas(): array
    {
        $todas = [
            'errores' => fn () => $this->errores(),
            'colas' => fn () => $this->colas(),
            'bold' => fn () => $this->bold(),
            'aviso-de-bold' => fn () => $this->avisoDeBold(),
            'respaldo-diario' => fn () => $this->respaldoDiario(),
            'respaldo-horario' => fn () => $this->respaldoHorario(),
            'prueba-de-restauracion' => fn () => $this->pruebaDeRestauracion(),
        ];

        foreach (array_keys((array) config('alertas.barridos')) as $comando) {
            $todas['barrido:'.$comando] = fn () => $this->barrido((string) $comando);
        }

        return $todas;
    }

    public function errores(): ?Hallazgo
    {
        $minutos = (int) config('alertas.errores.minutos');
        $maximo = (int) config('alertas.errores.maximo');
        $n = ContadorDeErrores::enLosUltimos($minutos);

        if ($n < $maximo) {
            return null;
        }

        return new Hallazgo(
            'muchos errores del servidor',
            "El servidor respondió {$n} errores 5xx en los últimos {$minutos} minutos (el tope es {$maximo}).",
            'El registro de Laravel (storage/logs) y Sentry si está activo; que la base de datos responda; '
            .'qué se desplegó por última vez.',
        );
    }

    public function colas(): ?Hallazgo
    {
        $masViejo = DB::table('jobs')->whereNull('reserved_at')->min('created_at');
        $minutos = $masViejo === null ? 0 : (int) floor((time() - (int) $masViejo) / 60);
        $topeMinutos = (int) config('rendimiento.colas.minutos_de_espera');
        $fallidos = DB::table('failed_jobs')->where('failed_at', '>=', now()->subHour())->count();
        $topeFallidos = (int) config('alertas.colas.fallidos_en_una_hora');

        $motivos = [];

        if ($minutos > $topeMinutos) {
            $motivos[] = "El trabajo más viejo de la cola lleva {$minutos} minutos esperando (el tope es {$topeMinutos}).";
        }

        if ($fallidos >= $topeFallidos) {
            $motivos[] = "Fallaron {$fallidos} trabajos en la última hora (el tope es {$topeFallidos}).";
        }

        if ($motivos === []) {
            return null;
        }

        return new Hallazgo(
            'la cola de trabajos está atascada',
            implode("\n", $motivos)."\nMientras siga así no salen avisos push, rutas ni cargas de catálogo.",
            'Que el contenedor de la cola (queue:work) esté vivo; `php artisan colas:comprobar`; '
            .'`php artisan queue:failed` para ver por qué fallaron.',
        );
    }

    public function bold(): ?Hallazgo
    {
        // Sin llave no hay cobros en línea que vigilar (local, pruebas o un entorno sin Bold).
        if ((string) config('services.bold.api_key') === '') {
            return null;
        }

        $error = '';

        // Dos intentos: un tropiezo suelto de la red no es una caída de Bold.
        for ($intento = 1; $intento <= 2; $intento++) {
            try {
                $this->bold->bancosPse();
                Cache::forget('alertas:bold:revisiones-fallidas');

                return null;
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        }

        // Bold tropieza y al rato contesta: se avisa solo si sigue caído varias vueltas seguidas.
        $seguidas = (int) Cache::get('alertas:bold:revisiones-fallidas', 0) + 1;
        Cache::put('alertas:bold:revisiones-fallidas', $seguidas, now()->addHour());

        if ($seguidas < (int) config('alertas.bold.revisiones_antes_de_avisar')) {
            return null;
        }

        return new Hallazgo(
            'Bold no responde',
            "La consulta de bancos PSE a Bold, que no cobra nada, lleva {$seguidas} revisiones seguidas fallando: ".mb_substr($error, 0, 300),
            'El estado de Bold y su soporte; `php artisan bold:comprobar`; que el servidor tenga salida a '
            .config('services.bold.base_url').'. Mientras tanto los pagos en línea pueden fallar.',
        );
    }

    public function avisoDeBold(): ?Hallazgo
    {
        if ((string) config('services.bold.api_key') === '') {
            return null;
        }

        $e = app(SaludDelAvisoDeBold::class)->estado();
        if ($e['sano']) {
            return null;
        }

        return new Hallazgo(
            'El aviso de pago de Bold no está llegando',
            "En las últimas {$e['horas']} h Bold confirmó {$e['cobros']} cobros y no llegó ningún aviso suyo"
            .($e['ultimo_aviso'] ? " (el último, {$e['ultimo_aviso']})" : ' (nunca ha llegado uno)')
            .'. Sin aviso, un pago solo se confirma mientras el cliente sigue en la pantalla de pago.',
            'En el panel de Bold, que el webhook apunte a '.url('/v1/webhooks/bold')
            .' y esté activo; y que la llave secreta del webhook sea la de BOLD_WEBHOOK_SECRET.',
        );
    }

    public function respaldoDiario(): ?Hallazgo
    {
        $horas = (int) config('alertas.respaldos.diario_horas');
        $fallo = Latido::ultimoFallo('respaldo-diario');
        $ultimo = Latido::ultimo('respaldo-diario');

        if ($fallo !== null && ($ultimo === null || $fallo['cuando']->gte($ultimo))) {
            return new Hallazgo(
                'falló la copia de seguridad diaria',
                'La copia falló el '.$fallo['cuando']->timezone('America/Bogota')->format('Y-m-d H:i')
                .' (hora de Colombia): '.mb_substr($fallo['motivo'], 0, 300),
                'El registro de Laravel; `php artisan configuracion:comprobar` (sección Respaldos); el acceso al bucket '
                .'de respaldos. Se puede repetir a mano con `php artisan backup:run`.',
            );
        }

        if (Latido::desde('respaldo-diario')->gt(now()->subHours($horas))) {
            return null;
        }

        return new Hallazgo(
            'no hay copia de seguridad diaria reciente',
            "La última copia diaria correcta tiene más de {$horas} horas.",
            'Que el planificador esté corriendo (schedule:run) y el registro de `backup:run`. '
            .'Se puede repetir a mano con `php artisan backup:run`.',
        );
    }

    public function respaldoHorario(): ?Hallazgo
    {
        $minutos = (int) config('respaldos.horario.alerta_minutos');
        $fallo = Latido::ultimoFallo('respaldo-horario');
        $ultimo = Latido::ultimo('respaldo-horario');

        if ($fallo !== null && ($ultimo === null || $fallo['cuando']->gte($ultimo))) {
            return new Hallazgo(
                'falló la copia horaria de la base',
                'La copia horaria falló el '.$fallo['cuando']->timezone('America/Bogota')->format('Y-m-d H:i')
                .' (hora de Colombia): '.mb_substr($fallo['motivo'], 0, 300).'
Sin ella se puede perder más de una hora.',
                'El registro de Laravel; el acceso al bucket de respaldos; repetirla a mano con `php artisan respaldos:horario`.',
            );
        }

        if (Latido::desde('respaldo-horario')->gt(now()->subMinutes($minutos))) {
            return null;
        }

        return new Hallazgo(
            'no hay copia horaria reciente de la base',
            "La última copia horaria correcta tiene más de {$minutos} minutos: hoy se perdería más de una hora.",
            'Que el planificador esté corriendo (schedule:run); `php artisan respaldos:horario` a mano.',
        );
    }

    public function pruebaDeRestauracion(): ?Hallazgo
    {
        $dias = (int) config('respaldos.prueba.alerta_dias');

        if (Latido::desde('prueba-de-restauracion')->gt(now()->subDays($dias))) {
            return null;
        }

        return new Hallazgo(
            'la prueba mensual de restauración no ha salido bien',
            "Hace más de {$dias} días que ninguna copia se restaura bien en la prueba automática.",
            'El último correo «Prueba de restauración»; correrla a mano con `php artisan respaldos:probar-restauracion` '
            .'y seguir docs/RESTAURAR-LA-BASE.md.',
        );
    }

    public function barrido(string $comando): ?Hallazgo
    {
        $minutos = (int) config('alertas.barridos.'.$comando);
        $desde = Latido::desde($comando);

        if ($desde->gt(now()->subMinutes($minutos))) {
            return null;
        }

        return new Hallazgo(
            "la tarea {$comando} no está corriendo",
            "La tarea programada `{$comando}` no termina desde el "
            .$desde->timezone('America/Bogota')->format('Y-m-d H:i').' (hora de Colombia); '
            ."debería hacerlo al menos cada {$minutos} minutos.",
            'Que el contenedor del planificador (schedule:run) esté vivo; un bloqueo de withoutOverlapping '
            ."colgado (`php artisan schedule:clear-cache`); correrla a mano: `php artisan {$comando}`.",
        );
    }
}
