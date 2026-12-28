<?php

declare(strict_types=1);

namespace App\Services\Negocios;

use App\Models\Business;
use App\Services\CierreDelDia;
use App\Services\CuadreDeCaja;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// El cierre guardado: la foto del día con su conteo; se puede volver a cerrar y vale el último.
class CierresDeLaTienda
{
    // El cierre de un día que nadie cerró: lleva la foto y lo esperado, pero la caja no se contó.
    public const NOTA_GENERADO = 'Cierre generado después: la caja no se contó';

    public const ROTULO_GENERADO = 'Sin contar · generado después';

    // Si el horario llega a medianoche, el día se cierra antes: pasada la medianoche ya es otro día.
    private const ANTES_DE_MEDIANOCHE = 30;

    // Lo que se compara para avisar que el día se movió después de cerrarlo.
    private const SE_VIGILA = [
        'ventas' => 'Ventas',
        'pedidos_entregados' => 'Pedidos entregados',
        'caja.debes_tener' => 'Efectivo que debía haber',
        'por_forma.efectivo.total' => 'Pedidos en efectivo',
        'por_forma.qr.total' => 'QR o datáfono',
        'por_forma.en_linea.total' => 'En la app',
        'por_forma.fiado.total' => 'Fiado',
        'mostrador.total' => 'Mostrador',
    ];

    public function __construct(
        private readonly HorarioDelNegocio $horario,
        private readonly CierreDelDia $cierre,
        private readonly CuadreDeCaja $cuadre,
    ) {}

    /** @return array{habilitado: bool, desde: ?string, motivo: ?string} */
    public function puedeCerrar(int $negocioId, ?CarbonInterface $ahora = null): array
    {
        $negocio = Business::query()->findOrFail($negocioId);
        $ahora = CarbonImmutable::instance($ahora ?? now())->setTimezone($negocio->timezone ?: config('app.timezone'));

        if (! $this->horario->tieneHorario($negocioId)) {
            return ['habilitado' => true, 'desde' => null, 'motivo' => 'Pon tu horario para que el cierre se habilite al terminar.'];
        }

        $fin = $this->horario->finDeLaJornada($negocio, $ahora);
        if ($fin === null) {
            return ['habilitado' => true, 'desde' => null, 'motivo' => 'Hoy no abres según tu horario.'];
        }

        $desde = $fin->addMinute();
        $manana = $ahora->startOfDay()->addDay();
        if ($desde >= $manana) {
            $desde = $manana->subMinutes(self::ANTES_DE_MEDIANOCHE);
        }

        return [
            'habilitado' => $ahora >= $desde,
            'desde' => $desde->toIso8601String(),
            'motivo' => $ahora >= $desde ? null : 'Se habilita a las '.$desde->locale('es')->isoFormat('h:mm a').', cuando termina tu horario.',
        ];
    }

    /** @return array<string, mixed> */
    public function cerrar(int $negocioId, int $quien, ?float $contado, ?string $nota): array
    {
        $puede = $this->puedeCerrar($negocioId);
        if (! $puede['habilitado']) {
            throw new HttpResponseException(response()->json([
                'message' => $puede['motivo'], 'code' => 'aun_abierta', 'desde' => $puede['desde'],
            ], 422));
        }

        $hoy = now()->startOfDay();

        return DB::transaction(function () use ($negocioId, $quien, $contado, $nota, $hoy) {
            $conteo = $contado !== null
                ? $this->cuadre->contar($negocioId, $quien, $contado, $nota)
                : ($this->cuadre->conteos($negocioId, $hoy)[0] ?? null);

            if ($conteo === null) {
                throw ValidationException::withMessages(['contado' => 'Cuenta la caja antes de cerrar el día.']);
            }

            $foto = $this->cierre->de($negocioId, $hoy);
            unset($foto['cierre'], $foto['puede_cerrar']);

            $id = (int) DB::table('cash_day_closings')->insertGetId([
                'business_id' => $negocioId,
                'day' => $hoy->toDateString(),
                'cash_day_count_id' => $conteo['id'],
                'expected_amount' => $conteo['esperado'],
                'counted_amount' => $conteo['contado'],
                'difference' => round($conteo['contado'] - $conteo['esperado'], 2),
                'notes' => $conteo['nota'],
                'snapshot' => json_encode($foto, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'closed_by' => $quien,
                'closed_at' => now(),
            ]);

            return $this->ultimoDelDia($negocioId, $hoy) ?? ['id' => $id];
        });
    }

    // Para un día pasado sin cierre: la misma foto de `cerrar`, sin conteo y marcado; null si ya tenía cierre.
    public function generarSinConteo(int $negocioId, CarbonInterface $dia, ?int $quien): ?int
    {
        $fecha = CarbonImmutable::instance($dia)->startOfDay();
        if ($fecha >= now()->startOfDay()) {
            throw new \InvalidArgumentException('Solo se genera el cierre de un día que ya pasó.');
        }

        return DB::transaction(function () use ($negocioId, $fecha, $quien) {
            // Dos generaciones a la vez no duplican: el candado es por tienda y día.
            DB::select('SELECT pg_advisory_xact_lock(?, ?)', [$negocioId, (int) $fecha->format('Ymd')]);
            if (DB::table('cash_day_closings')->where('business_id', $negocioId)->where('day', $fecha->toDateString())->exists()) {
                return null;
            }

            $foto = $this->cierre->de($negocioId, $fecha);
            unset($foto['cierre'], $foto['puede_cerrar']);

            return (int) DB::table('cash_day_closings')->insertGetId([
                'business_id' => $negocioId,
                'day' => $fecha->toDateString(),
                'cash_day_count_id' => null,
                'expected_amount' => round((float) $foto['caja']['debes_tener'], 2),
                'counted_amount' => null,
                'difference' => null,
                'generated' => true,
                'notes' => self::NOTA_GENERADO,
                'snapshot' => json_encode($foto, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'closed_by' => $quien,
                'closed_at' => now(),
            ]);
        });
    }

    /** @return array<string, mixed>|null */
    public function ultimoDelDia(int $negocioId, CarbonInterface $dia): ?array
    {
        $fila = $this->consulta($negocioId)->where('c.day', $dia->toDateString())->orderByDesc('c.id')->first();

        return $fila ? $this->renglon($fila) + ['veces' => $this->veces($negocioId, (string) $fila->day)] : null;
    }

    // Un renglón por día del rango, el más reciente arriba; los días sin cierre también se ven.
    /** @return list<array<string, mixed>> */
    public function historial(int $negocioId, CarbonInterface $desde, CarbonInterface $hasta): array
    {
        $filas = $this->consulta($negocioId)
            ->whereBetween('c.day', [$desde->toDateString(), $hasta->toDateString()])
            ->orderByDesc('c.id')->get()->groupBy(fn ($f) => (string) $f->day);

        $dias = [];
        for ($d = CarbonImmutable::instance($hasta)->startOfDay(); $d >= CarbonImmutable::instance($desde)->startOfDay(); $d = $d->subDay()) {
            $del = $filas->get($d->toDateString());
            $dias[] = $del
                ? $this->renglon($del->first()) + ['veces' => $del->count()]
                : ['fecha' => $d->toDateString(), 'estado' => 'sin_cerrar'];
        }

        return $dias;
    }

    /** @return array<string, mixed>|null */
    public function detalle(int $negocioId, int $id): ?array
    {
        $fila = $this->consulta($negocioId)->where('c.id', $id)->addSelect('c.snapshot')->first();
        if ($fila === null) {
            return null;
        }

        $foto = json_decode((string) $fila->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $del = $this->consulta($negocioId)->where('c.day', $fila->day)->orderByDesc('c.id')->get();
        $hoy = $this->cierre->de($negocioId, CarbonImmutable::parse((string) $fila->day));

        return [
            'cierre' => $this->renglon($fila),
            'foto' => $foto,
            'cierres_del_dia' => $del->map(fn ($f) => $this->renglon($f))->values()->all(),
            'cambios' => $this->cambios($foto, $hoy),
        ];
    }

    /**
     * @param  array<string, mixed>  $antes
     * @param  array<string, mixed>  $ahora
     * @return list<array{campo: string, rotulo: string, antes: float, ahora: float}>
     */
    private function cambios(array $antes, array $ahora): array
    {
        $cambios = [];
        foreach (self::SE_VIGILA as $campo => $rotulo) {
            $a = round((float) data_get($antes, $campo, 0), 2);
            $b = round((float) data_get($ahora, $campo, 0), 2);
            if ($a !== $b) {
                $cambios[] = ['campo' => $campo, 'rotulo' => $rotulo, 'antes' => $a, 'ahora' => $b];
            }
        }

        return $cambios;
    }

    private function consulta(int $negocioId): Builder
    {
        return DB::table('cash_day_closings as c')
            ->leftJoin('users as u', 'u.id', '=', 'c.closed_by')
            ->where('c.business_id', $negocioId)
            ->select(['c.id', 'c.day', 'c.expected_amount', 'c.counted_amount', 'c.difference', 'c.notes', 'c.generated',
                'c.closed_at', 'u.name as closed_by_name', DB::raw("(c.snapshot->>'ventas')::numeric as ventas")]);
    }

    private function veces(int $negocioId, string $dia): int
    {
        return DB::table('cash_day_closings')->where('business_id', $negocioId)->where('day', $dia)->count();
    }

    /** @return array<string, mixed> */
    private function renglon(object $f): array
    {
        $generado = (bool) $f->generated;
        $diferencia = $generado ? null : round((float) $f->difference, 2);

        return [
            'id' => (int) $f->id,
            'fecha' => (string) $f->day,
            // Sin conteo no hay cuadre: ni cuadró ni faltó.
            'estado' => match (true) {
                $generado => 'sin_contar',
                $diferencia === 0.0 => 'cuadro',
                $diferencia < 0 => 'falto',
                default => 'sobro',
            },
            'generado' => $generado,
            'rotulo' => $generado ? self::ROTULO_GENERADO : null,
            'esperado' => round((float) $f->expected_amount, 2),
            'contado' => $generado ? null : round((float) $f->counted_amount, 2),
            'diferencia' => $diferencia,
            'nota' => $f->notes,
            'ventas' => round((float) $f->ventas, 2),
            'quien' => $f->closed_by_name,
            'at' => $f->closed_at,
        ];
    }
}
