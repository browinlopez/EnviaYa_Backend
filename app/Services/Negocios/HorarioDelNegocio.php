<?php

declare(strict_types=1);

namespace App\Services\Negocios;

use App\Models\Business;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

// Sin horario está abierta; horario y pausa cierran los dos; la excepción manda en su día.
final class HorarioDelNegocio
{
    // ISO-8601 (1 lunes … 7 domingo), como el CHECK de la tabla; el dayOfWeek de Carbon empieza en 0.
    public const LUNES = 1;

    public const DOMINGO = 7;

    // La tabla exige abre < cierra: «18:00 a 02:00» se guarda como 18:00-24:00 y 00:00-02:00.
    public const MEDIANOCHE = '24:00:00';

    // Ocho y no siete: una tienda que solo abre los domingos, preguntada un domingo ya cerrado.
    private const DIAS_QUE_SE_MIRAN = 8;

    // Solo el horario; la pausa la junta `Business::recibiendoAhora`.
    public function abiertoAhora(Business $negocio, ?CarbonInterface $cuando = null): bool
    {
        if (! $this->tieneHorario((int) $negocio->getKey())) {
            return true;
        }

        $ahora = $this->enSuZona($negocio, $cuando);
        $hora = $ahora->format('H:i:s');

        foreach ($this->franjasDelDia($negocio, $ahora) as [$abre, $cierra]) {
            if ($hora >= $abre && $hora < $cierra) {
                return true;
            }
        }

        return false;
    }

    // Próxima apertura por horario; nula sin horario o si no abre en los próximos ocho días.
    public function abreDespuesDe(Business $negocio, ?CarbonInterface $cuando = null): ?CarbonImmutable
    {
        if (! $this->tieneHorario((int) $negocio->getKey())) {
            return null;
        }

        $desde = $this->enSuZona($negocio, $cuando);

        for ($salto = 0; $salto < self::DIAS_QUE_SE_MIRAN; $salto++) {
            $dia = $desde->addDays($salto)->startOfDay();

            foreach ($this->franjasDelDia($negocio, $dia) as [$abre]) {
                if ($salto === 0 && $desde->format('H:i:s') >= $abre) {
                    continue;
                }

                return $dia->setTimeFromTimeString($abre);
            }
        }

        return null;
    }

    // Cuándo vuelve a recibir pedidos sumando pausa y horario; nula si está abierta o no se sabe.
    public function proximaApertura(Business $negocio, ?CarbonInterface $cuando = null): ?CarbonImmutable
    {
        $ahora = CarbonImmutable::instance($cuando ?? CarbonImmutable::now());

        if ($negocio->interruptor_encendido) {
            return $this->abiertoAhora($negocio, $ahora) ? null : $this->abreDespuesDe($negocio, $ahora);
        }

        if ($negocio->accepting_until === null) {
            return null;
        }

        $vuelve = CarbonImmutable::instance($negocio->accepting_until);

        return $this->abiertoAhora($negocio, $vuelve) ? $vuelve : $this->abreDespuesDe($negocio, $vuelve);
    }

    // Los días ya resueltos para el comprador: la app no repite la regla de excepción sobre semana.
    /** @return list<array{fecha: string, franjas: list<array{abre: string, cierra: string}>|null, motivo: ?string}> */
    public function diasResueltos(Business $negocio, ?CarbonInterface $desde = null): array
    {
        $configurado = $this->tieneHorario((int) $negocio->getKey());
        $hoy = $this->enSuZona($negocio, $desde)->startOfDay();
        $motivos = collect($this->excepciones((int) $negocio->getKey(), $hoy))->pluck('motivo', 'fecha');
        $dias = [];

        for ($salto = 0; $salto < self::DIAS_QUE_SE_MIRAN; $salto++) {
            $dia = $hoy->addDays($salto);
            $fecha = $dia->toDateString();

            $dias[] = [
                'fecha' => $fecha,
                // Nula es «abierta siempre»: sin horario tampoco cierra un festivo apuntado.
                'franjas' => $configurado ? array_map(fn (array $f) => [
                    'abre' => $this->hhmm($f[0]),
                    'cierra' => $this->hhmm($f[1]),
                ], $this->franjasDelDia($negocio, $dia)) : null,
                'motivo' => $motivos->get($fecha),
            ];
        }

        return $dias;
    }

    // Los siete días siempre presentes y los cruces de medianoche vueltos a unir.
    /** @return array<int, list<array{abre: string, cierra: string}>> */
    public function semana(int $negocioId): array
    {
        $filas = DB::table('business_hour_intervals')
            ->where('business_id', $negocioId)
            ->where('is_active', true)
            ->orderBy('day_of_week')->orderBy('opens_at')
            ->get(['day_of_week', 'opens_at', 'closes_at']);

        $semana = array_fill_keys(range(self::LUNES, self::DOMINGO), []);

        foreach ($filas as $f) {
            $semana[(int) $f->day_of_week][] = [
                'abre' => $this->hhmm((string) $f->opens_at),
                'cierra' => $this->hhmm((string) $f->closes_at),
            ];
        }

        return $this->volverAUnirLasDeMedianoche($semana);
    }

    // Solo de hoy en adelante: las pasadas quedan como registro pero no ayudan a ver la próxima.
    /** @return list<array{fecha: string, cerrado: bool, abre: ?string, cierra: ?string, motivo: ?string}> */
    public function excepciones(int $negocioId, ?CarbonInterface $desde = null): array
    {
        return DB::table('business_hour_exceptions')
            ->where('business_id', $negocioId)
            ->where('exception_date', '>=', ($desde ?? CarbonImmutable::now())->toDateString())
            ->orderBy('exception_date')
            ->get()
            ->map(fn ($e) => [
                'fecha' => CarbonImmutable::parse((string) $e->exception_date)->toDateString(),
                'cerrado' => (bool) $e->is_closed,
                'abre' => $e->opens_at === null ? null : $this->hhmm((string) $e->opens_at),
                'cierra' => $e->closes_at === null ? null : $this->hhmm((string) $e->closes_at),
                'motivo' => $e->reason,
            ])->values()->all();
    }

    // Reemplaza la semana; borra porque el UNIQUE no mira `is_active` y la fila apagada estorba.
    /** @param  array<int|string, list<array{abre: string, cierra: string}>>  $semana */
    public function guardar(int $negocioId, array $semana): void
    {
        $filas = [];

        foreach ($semana as $dia => $franjas) {
            foreach ($franjas as ['abre' => $abre, 'cierra' => $cierra]) {
                foreach ($this->partirEnMedianoche((int) $dia, $abre, $cierra) as [$d, $a, $c]) {
                    $filas[] = [
                        'business_id' => $negocioId,
                        'day_of_week' => $d,
                        'opens_at' => $a,
                        'closes_at' => $c,
                        'is_active' => true,
                    ];
                }
            }
        }

        DB::transaction(function () use ($negocioId, $filas): void {
            DB::table('business_hour_intervals')->where('business_id', $negocioId)->delete();

            if ($filas !== []) {
                DB::table('business_hour_intervals')->insert($filas);
            }
        });
    }

    // Un día por llamada: reenviar la lista entera es como se pierden los festivos ya puestos.
    public function ponerExcepcion(
        int $negocioId,
        string $fecha,
        bool $cerrado,
        ?string $abre = null,
        ?string $cierra = null,
        ?string $motivo = null,
    ): void {
        DB::table('business_hour_exceptions')->updateOrInsert(
            ['business_id' => $negocioId, 'exception_date' => $fecha],
            [
                'is_closed' => $cerrado,
                // El CHECK de la tabla exige las dos horas o ninguna.
                'opens_at' => $cerrado ? null : $this->hms((string) $abre),
                'closes_at' => $cerrado ? null : $this->hms((string) $cierra),
                'reason' => $motivo,
            ],
        );
    }

    public function quitarExcepcion(int $negocioId, string $fecha): bool
    {
        return DB::table('business_hour_exceptions')
            ->where('business_id', $negocioId)
            ->where('exception_date', $fecha)
            ->delete() > 0;
    }

    // Cuándo termina la última franja del día en su zona; nula si ese día no abre o no hay horario.
    public function finDeLaJornada(Business $negocio, CarbonInterface $dia): ?CarbonImmutable
    {
        $fecha = $this->enSuZona($negocio, $dia)->startOfDay();
        $franjas = $this->franjasDelDia($negocio, $fecha);
        if ($franjas === []) {
            return null;
        }

        $cierra = max(array_map(fn (array $f) => $f[1] === '00:00:00' ? self::MEDIANOCHE : $f[1], $franjas));
        [$h, $m, $s] = array_map('intval', explode(':', $cierra));

        return $fecha->addHours($h)->addMinutes($m)->addSeconds($s);
    }

    public function tieneHorario(int $negocioId): bool
    {
        return DB::table('business_hour_intervals')
            ->where('business_id', $negocioId)
            ->where('is_active', true)
            ->exists();
    }

    // Lo mismo que `abiertoAhora` en SQL; la hora la pone PHP para que haya un solo reloj.
    /** @return array{0: string, 1: list<string>} */
    public static function sqlDeAbierto(?CarbonInterface $cuando = null, string $tabla = 'businesses'): array
    {
        $local = "(?::timestamptz AT TIME ZONE {$tabla}.timezone)";

        $sql = <<<SQL
            (
                NOT EXISTS (
                    SELECT 1 FROM app.business_hour_intervals i
                    WHERE i.business_id = {$tabla}.id AND i.is_active
                )
                OR CASE WHEN EXISTS (
                    SELECT 1 FROM app.business_hour_exceptions e
                    WHERE e.business_id = {$tabla}.id AND e.exception_date = {$local}::date
                ) THEN EXISTS (
                    SELECT 1 FROM app.business_hour_exceptions e
                    WHERE e.business_id = {$tabla}.id AND e.exception_date = {$local}::date
                      AND NOT e.is_closed
                      AND {$local}::time >= e.opens_at AND {$local}::time < e.closes_at
                ) ELSE EXISTS (
                    SELECT 1 FROM app.business_hour_intervals i
                    WHERE i.business_id = {$tabla}.id AND i.is_active
                      AND i.day_of_week = EXTRACT(ISODOW FROM {$local})
                      AND {$local}::time >= i.opens_at AND {$local}::time < i.closes_at
                ) END
            )
            SQL;

        $instante = CarbonImmutable::instance($cuando ?? CarbonImmutable::now())->toIso8601String();

        // Se cuentan los `?` para que cambiar el SQL no deje ataduras de menos.
        return [$sql, array_fill(0, substr_count($sql, '?'), $instante)];
    }

    // Las franjas que rigen un día, con la excepción por encima de la semana.
    /** @return list<array{0: string, 1: string}> */
    private function franjasDelDia(Business $negocio, CarbonInterface $dia): array
    {
        $excepcion = DB::table('business_hour_exceptions')
            ->where('business_id', $negocio->getKey())
            ->where('exception_date', $dia->toDateString())
            ->first();

        if ($excepcion !== null) {
            return $excepcion->is_closed
                ? []
                : [[$this->hms((string) $excepcion->opens_at), $this->hms((string) $excepcion->closes_at)]];
        }

        return DB::table('business_hour_intervals')
            ->where('business_id', $negocio->getKey())
            ->where('is_active', true)
            ->where('day_of_week', $dia->dayOfWeekIso)
            ->orderBy('opens_at')
            ->get(['opens_at', 'closes_at'])
            ->map(fn ($f) => [$this->hms((string) $f->opens_at), $this->hms((string) $f->closes_at)])
            ->values()->all();
    }

    /** @return list<array{0: int, 1: string, 2: string}> */
    private function partirEnMedianoche(int $dia, string $abre, string $cierra): array
    {
        $a = $this->hms($abre);
        $c = $this->hms($cierra);

        // El selector de hora no escribe 24:00: «hasta las 00:00» es medianoche exacta, no un cruce.
        if ($c === '00:00:00') {
            return [[$dia, $a, self::MEDIANOCHE]];
        }

        if ($c > $a) {
            return [[$dia, $a, $c]];
        }

        return [
            [$dia, $a, self::MEDIANOCHE],
            [$this->diaSiguiente($dia), '00:00:00', $c],
        ];
    }

    // El dueño escribió «18:00 a 02:00» y eso es lo que tiene que volver a ver.
    /**
     * @param  array<int, list<array{abre: string, cierra: string}>>  $semana
     * @return array<int, list<array{abre: string, cierra: string}>>
     */
    private function volverAUnirLasDeMedianoche(array $semana): array
    {
        // Por claves y leyendo de `$semana`: un foreach por valor vería el día siguiente sin unir.
        foreach (array_keys($semana) as $dia) {
            foreach (array_keys($semana[$dia]) as $i) {
                if ($this->hms($semana[$dia][$i]['cierra']) !== self::MEDIANOCHE) {
                    continue;
                }

                $siguiente = $this->diaSiguiente($dia);
                $madrugada = null;

                foreach ($semana[$siguiente] as $j => $otra) {
                    // Una franja de 00:00 a 24:00 es un día entero abierto, no la cola de un cruce.
                    if ($this->hms($otra['abre']) === '00:00:00'
                        && $this->hms($otra['cierra']) !== self::MEDIANOCHE) {
                        $madrugada = $j;
                        break;
                    }
                }

                if ($madrugada === null) {
                    continue;
                }

                $semana[$dia][$i]['cierra'] = $semana[$siguiente][$madrugada]['cierra'];
                unset($semana[$siguiente][$madrugada]);
                $semana[$siguiente] = array_values($semana[$siguiente]);
            }
        }

        return $semana;
    }

    private function diaSiguiente(int $dia): int
    {
        return $dia === self::DOMINGO ? self::LUNES : $dia + 1;
    }

    // La hora se mira en la zona del negocio, no en la del servidor.
    private function enSuZona(Business $negocio, ?CarbonInterface $cuando = null): CarbonImmutable
    {
        return CarbonImmutable::instance($cuando ?? CarbonImmutable::now())
            ->setTimezone($negocio->timezone ?: config('app.timezone'));
    }

    private function hms(string $hora): string
    {
        return substr($hora, 0, 5).':'.(substr($hora, 6, 2) ?: '00');
    }

    private function hhmm(string $hora): string
    {
        return substr($hora, 0, 5);
    }
}
