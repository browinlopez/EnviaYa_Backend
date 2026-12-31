<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexNoticeSetting;
use App\Models\Conjunto\ComplexStaff;
use App\Queries\LibroDeLaPorteria;
use App\Support\FechaIso;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// De fábrica, desde las 5:30 p. m. y con 3 horas adentro (2026-12-28). Cada conjunto lo cambia.
final class AlarmaDeVehiculos
{
    private const ZONA = 'America/Bogota';

    // Después de dos días lo más probable es una salida sin anotar, no un carro adentro.
    private const DIAS_A_LA_VISTA = 2;

    /** Las clases que traen vehículo de visita: el domiciliario tiene su propio umbral. */
    public const CLASES = ['visitante', 'servicio'];

    // Lo que llegue más tarde: la hora del conjunto en el día que entró o sus horas adentro.
    public static function suenaALas(string $entro, ComplexNoticeSetting $regla): CarbonImmutable
    {
        $entrada = CarbonImmutable::parse($entro)->setTimezone(self::ZONA);

        return $entrada->addHours($regla->vehicle_alert_hours)->max($entrada->setTimeFromTimeString($regla->vehicle_alert_from));
    }

    /** @return array{alarma_vehiculo: bool, alarma_desde: ?string} */
    public static function de(object $entrada, ComplexNoticeSetting $regla): array
    {
        if (! in_array($entrada->kind, self::CLASES, true) || empty($entrada->vehicle_plate)) {
            return ['alarma_vehiculo' => false, 'alarma_desde' => null];
        }
        $suena = self::suenaALas((string) $entrada->created_at, $regla);

        return ['alarma_vehiculo' => $suena->lessThanOrEqualTo(now()), 'alarma_desde' => FechaIso::de($suena->toDateTimeString())];
    }

    /** El vehículo que pasó la medianoche sigue a la vista en «Siguen adentro». */
    public static function siguenAdentro(Builder $q): Builder
    {
        return $q->whereNotNull('e.vehicle_plate')->whereIn('e.kind', self::CLASES)
            ->where('e.created_at', '>=', now()->subDays(self::DIAS_A_LA_VISTA));
    }

    public function avisar(): int
    {
        $candidatas = DB::table('complex_entries')
            ->whereNull('exited_at')->whereNull('vehicle_alerted_at')->whereNotNull('vehicle_plate')
            ->whereIn('kind', array_map(LibroDeLaPorteria::clase(...), self::CLASES))
            ->whereBetween('created_at', [now()->subDays(self::DIAS_A_LA_VISTA), now()->subHour()])
            ->orderBy('id')->get(['id', 'complex_id', 'vehicle_plate', 'visitor_name', 'created_at']);

        $avisadas = 0;
        $reglas = [];
        foreach ($candidatas as $e) {
            $regla = $reglas[$e->complex_id] ??= ComplexNoticeSetting::de((int) $e->complex_id);
            // Condicionado: si salió hace un segundo o ya se avisó, no se repite.
            $gano = self::suenaALas((string) $e->created_at, $regla)->lessThanOrEqualTo(now())
                && DB::table('complex_entries')->where('id', $e->id)->whereNull('vehicle_alerted_at')->whereNull('exited_at')
                    ->update(['vehicle_alerted_at' => now()]) === 1;
            if (! $gano) {
                continue;
            }
            $avisadas++;
            $horas = (int) floor(CarbonImmutable::parse((string) $e->created_at)->diffInHours(now()));
            AvisarAlConjunto::dispatch($this->quienes((int) $e->complex_id), 'vehiculo_sin_salir',
                "El vehículo {$e->vehicle_plate} de {$e->visitor_name} lleva {$horas} horas adentro y ya debe salir.",
                ['complex_id' => (int) $e->complex_id, 'entry_id' => (int) $e->id]);
        }

        return $avisadas;
    }

    /** @return list<int> */
    private function quienes(int $complexId): array
    {
        $enTurno = DB::table('complex_shifts')->where('complex_id', $complexId)->whereNull('ended_at')->pluck('user_id');
        $administran = ComplexStaff::where('complex_id', $complexId)->where('role', ComplexStaff::DUENO)
            ->where('is_active', true)->pluck('user_id');

        return $enTurno->merge($administran)->map(fn ($id) => (int) $id)->unique()->values()->all();
    }
}
