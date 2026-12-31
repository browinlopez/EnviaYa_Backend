<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexArea;
use App\Models\Conjunto\ComplexAreaBooking;
use App\Models\Conjunto\ComplexStaff;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// Reserva la administración a nombre del apartamento, o la pide el vecino desde la app.
final class ZonasComunes
{
    public const CRUCE = 'cruce';

    // No es una regla del conjunto: solo hasta dónde llega el calendario.
    public const DIAS_POR_DELANTE = 365;

    public function __construct(private readonly UnidadDelConjunto $unidades) {}

    /** @return Collection<int, ComplexArea> */
    public function zonas(int $complexId): Collection
    {
        return ComplexArea::where('complex_id', $complexId)->orderBy('name')->get();
    }

    /** @param array<string, mixed> $datos */
    public function guardarZona(int $complexId, ?int $id, array $datos): ?ComplexArea
    {
        $zona = $id === null ? new ComplexArea(['complex_id' => $complexId])
            : ComplexArea::where('complex_id', $complexId)->whereKey($id)->first();
        if (! $zona) {
            return null;
        }

        $repetida = ComplexArea::where('complex_id', $complexId)->whereRaw('lower(name) = ?', [mb_strtolower(trim((string) $datos['name']))])
            ->when($id !== null, fn ($q) => $q->whereKeyNot($id))->exists();
        if ($repetida) {
            throw new RuntimeException('Ya hay una zona con ese nombre.');
        }

        $dias = array_values(array_unique(array_map(intval(...), $datos['weekdays'] ?? $zona->weekdays)));
        sort($dias);
        $zona->fill([
            'weekdays' => $dias,
            'name' => trim((string) $datos['name']), 'capacity' => $datos['capacity'] ?? null,
            'opens_at' => $datos['opens_at'], 'closes_at' => $datos['closes_at'], 'slot_minutes' => (int) $datos['slot_minutes'],
            'rules' => $datos['rules'] ?? null, 'is_active' => (bool) ($datos['is_active'] ?? true),
            'requires_approval' => (bool) ($datos['requires_approval'] ?? $zona->requires_approval ?? true),
        ])->save();

        return $zona;
    }

    /**
     * @param  list<string>  $estados
     * @return list<array<string, mixed>>
     */
    public function reservas(int $complexId, CarbonInterface $desde, CarbonInterface $hasta, ?int $zonaId, array $estados): array
    {
        return DB::table('complex_area_bookings as b')
            ->join('complex_areas as a', 'a.id', '=', 'b.complex_area_id')
            ->join('complex_units as u', 'u.id', '=', 'b.complex_unit_id')
            ->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->where('b.complex_id', $complexId)
            ->where('b.starts_at', '<', $hasta)->where('b.ends_at', '>', $desde)
            ->whereIn('b.status', $estados)
            ->when($zonaId, fn ($q) => $q->where('b.complex_area_id', $zonaId))
            ->orderBy('b.starts_at')->limit(500)
            ->get(['b.id', 'b.complex_area_id', 'a.name as area', 't.code as tower', 'u.unit_code as apartment',
                'b.starts_at', 'b.ends_at', 'b.status', 'b.note'])
            ->map(fn ($b) => [
                'id' => (int) $b->id, 'area_id' => (int) $b->complex_area_id, 'area' => $b->area,
                'tower' => $b->tower, 'apartment' => $b->apartment, 'status' => $b->status, 'note' => $b->note,
                'starts_at' => Carbon::parse($b->starts_at)->toIso8601String(),
                'ends_at' => Carbon::parse($b->ends_at)->toIso8601String(),
            ])->values()->all();
    }

    /** @param array<string, mixed> $datos */
    public function reservar(int $complexId, int $porQuien, array $datos): ComplexAreaBooking
    {
        $zona = ComplexArea::where('complex_id', $complexId)->whereKey((int) $datos['area_id'])->where('is_active', true)->first();
        if (! $zona) {
            throw new RuntimeException('Esa zona no existe o está cerrada.');
        }

        $inicio = Carbon::parse((string) $datos['starts_at'])->setTimezone(config('app.timezone'));
        $fin = Carbon::parse((string) $datos['ends_at'])->setTimezone(config('app.timezone'));
        $abre = $inicio->copy()->setTimeFromTimeString((string) $zona->opens_at);
        $cierra = $inicio->copy()->setTimeFromTimeString((string) $zona->closes_at);
        if (! self::abreEse($zona, $inicio)) {
            throw new RuntimeException('Esa zona no se reserva ese día de la semana.');
        }
        if ($inicio->lt($abre) || $fin->gt($cierra) || ! $inicio->isSameDay($fin)) {
            throw new RuntimeException('La zona abre de '.substr((string) $zona->opens_at, 0, 5).' a '.substr((string) $zona->closes_at, 0, 5).'.');
        }
        if ($inicio->diffInMinutes($fin) > $zona->slot_minutes) {
            throw new RuntimeException("Cada reserva dura máximo {$zona->slot_minutes} minutos.");
        }

        $unidad = $this->unidades->buscarOCrear($complexId, $datos['tower'] ?? null, $datos['apartment'] ?? null);
        if ($unidad === null) {
            throw new RuntimeException('Escribe la torre y el apartamento de la reserva.');
        }

        return $this->sinCruce(function () use ($zona, $complexId, $unidad, $inicio, $fin, $datos, $porQuien) {
            $reserva = ComplexAreaBooking::create([
                'complex_area_id' => $zona->id, 'complex_id' => $complexId, 'complex_unit_id' => $unidad,
                'starts_at' => $inicio, 'ends_at' => $fin, 'status' => ComplexAreaBooking::CONFIRMADA,
                'note' => $datos['note'] ?? null, 'created_by' => $porQuien,
            ]);
            $this->alConfirmar($reserva, $zona);

            return $reserva;
        });
    }

    // Franjas fijas desde que abre: dos vecinos piden la misma hora o ninguna, sin huecos sueltos.
    /** @return list<array{starts_at: string, ends_at: string, libre: bool}>|null */
    public function franjas(int $complexId, int $zonaId, CarbonInterface $dia): ?array
    {
        $zona = ComplexArea::where('complex_id', $complexId)->whereKey($zonaId)->where('is_active', true)->first();
        if (! $zona) {
            return null;
        }

        if (! self::abreEse($zona, $dia)) {
            return [];
        }

        $abre = Carbon::instance($dia)->setTimeFromTimeString((string) $zona->opens_at);
        $cierra = Carbon::instance($dia)->setTimeFromTimeString((string) $zona->closes_at);
        $ocupadas = ComplexAreaBooking::where('complex_area_id', $zona->id)->where('status', ComplexAreaBooking::CONFIRMADA)
            ->where('starts_at', '<', $cierra)->where('ends_at', '>', $abre)->get(['starts_at', 'ends_at']);
        $limite = now()->addDays(self::DIAS_POR_DELANTE)->endOfDay();

        $franjas = [];
        for ($i = $abre->copy(); ($f = $i->copy()->addMinutes($zona->slot_minutes))->lte($cierra); $i = $f) {
            $franjas[] = [
                'starts_at' => $i->toIso8601String(), 'ends_at' => $f->toIso8601String(),
                'libre' => $i->isFuture() && $i->lte($limite)
                    && ! $ocupadas->contains(fn ($o) => $o->starts_at->lt($f) && $o->ends_at->gt($i)),
            ];
        }

        return $franjas;
    }

    public function pedir(int $complexId, int $unidad, int $porQuien, int $zonaId, CarbonInterface $inicio, ?string $nota): ComplexAreaBooking
    {
        $inicio = Carbon::instance($inicio)->setTimezone(config('app.timezone'));

        return $this->sinCruce(function () use ($complexId, $unidad, $porQuien, $zonaId, $inicio, $nota) {
            // Bloquea el apartamento: dos personas de la misma casa no piden dos veces la misma hora.
            DB::table('complex_units')->where('id', $unidad)->lockForUpdate()->first(['id']);
            $zona = ComplexArea::where('complex_id', $complexId)->whereKey($zonaId)->where('is_active', true)->lockForUpdate()->first();
            if (! $zona) {
                throw new RuntimeException('Esa zona no existe o está cerrada.');
            }

            if (! self::abreEse($zona, $inicio)) {
                throw new RuntimeException('Esa zona no se reserva ese día de la semana.');
            }
            $franja = collect($this->franjas($complexId, $zonaId, $inicio))
                ->first(fn ($f) => Carbon::parse($f['starts_at'])->equalTo($inicio));
            if ($franja === null) {
                throw new RuntimeException('Escoge una de las horas de la lista.');
            }
            if (! $franja['libre']) {
                throw new RuntimeException($inicio->isFuture() && $inicio->lte(now()->addDays(self::DIAS_POR_DELANTE)->endOfDay())
                    ? self::CRUCE : 'Escoge un día entre hoy y un año.');
            }

            $vivas = ComplexAreaBooking::where('complex_unit_id', $unidad)->whereIn('status', ComplexAreaBooking::VIVAS)
                ->where('starts_at', '>', now())->get(['complex_area_id', 'starts_at']);
            if ($vivas->contains(fn ($b) => (int) $b->complex_area_id === $zonaId && $b->starts_at->equalTo($inicio))) {
                throw new RuntimeException('Tu apartamento ya pidió esa hora.');
            }

            $reserva = ComplexAreaBooking::create([
                'complex_area_id' => $zona->id, 'complex_id' => $complexId, 'complex_unit_id' => $unidad,
                'starts_at' => $inicio, 'ends_at' => Carbon::parse($franja['ends_at']), 'note' => $nota, 'created_by' => $porQuien,
                'status' => $zona->requires_approval ? ComplexAreaBooking::PENDIENTE : ComplexAreaBooking::CONFIRMADA,
            ]);
            $zona->requires_approval ? $this->avisarAlAdministrador($reserva, $zona) : $this->alConfirmar($reserva, $zona);

            return $reserva;
        });
    }

    public function aprobar(int $complexId, int $id, int $porQuien): ?ComplexAreaBooking
    {
        return $this->sinCruce(function () use ($complexId, $id, $porQuien) {
            $reserva = $this->pendiente($complexId, $id);
            if (! $reserva) {
                return null;
            }
            if ($reserva->starts_at->isPast()) {
                throw new RuntimeException('Esa hora ya pasó.');
            }
            $reserva->update(['status' => ComplexAreaBooking::CONFIRMADA, 'decided_by' => $porQuien, 'decided_at' => now()]);
            $this->alConfirmar($reserva, ComplexArea::findOrFail($reserva->complex_area_id));

            return $reserva;
        });
    }

    public function rechazar(int $complexId, int $id, int $porQuien, ?string $motivo): ?ComplexAreaBooking
    {
        return DB::transaction(function () use ($complexId, $id, $porQuien, $motivo) {
            $reserva = $this->pendiente($complexId, $id);
            if ($reserva) {
                $this->marcarRechazada($reserva, $porQuien, $motivo);
            }

            return $reserva;
        });
    }

    /** @return list<array<string, mixed>> */
    public function deLaUnidad(int $complexId, int $unidad, CarbonInterface $desde): array
    {
        return ComplexAreaBooking::query()->join('complex_areas as a', 'a.id', '=', 'complex_area_bookings.complex_area_id')
            ->where('complex_area_bookings.complex_id', $complexId)->where('complex_unit_id', $unidad)
            ->where('complex_area_bookings.created_at', '>=', $desde)
            ->orderByDesc('starts_at')->limit(100)
            ->get(['complex_area_bookings.*', 'a.name as area'])
            ->map(fn (ComplexAreaBooking $b) => [
                'id' => (int) $b->id, 'area' => $b->getAttribute('area'), 'status' => $b->status, 'note' => $b->note,
                'starts_at' => $b->starts_at->toIso8601String(), 'ends_at' => $b->ends_at->toIso8601String(),
                'decision_note' => $b->decision_note,
                'cancelable' => $b->starts_at->isFuture() && in_array($b->status, ComplexAreaBooking::VIVAS, true),
            ])->values()->all();
    }

    private static function abreEse(ComplexArea $zona, CarbonInterface $dia): bool
    {
        return in_array($dia->isoWeekday(), $zona->weekdays, true);
    }

    private function pendiente(int $complexId, int $id): ?ComplexAreaBooking
    {
        $reserva = ComplexAreaBooking::where('complex_id', $complexId)->whereKey($id)->lockForUpdate()->first();
        if ($reserva && $reserva->status !== ComplexAreaBooking::PENDIENTE) {
            throw new RuntimeException('Esa solicitud ya se respondió o el vecino la canceló.');
        }

        return $reserva;
    }

    // La hora ya es de alguien: a los demás que la pidieron se les dice, en vez de dejarlos esperando.
    private function alConfirmar(ComplexAreaBooking $reserva, ComplexArea $zona): void
    {
        ComplexAreaBooking::where('complex_area_id', $zona->id)->where('status', ComplexAreaBooking::PENDIENTE)
            ->whereKeyNot($reserva->id)->where('starts_at', '<', $reserva->ends_at)->where('ends_at', '>', $reserva->starts_at)
            ->lockForUpdate()->get()
            ->each(fn ($otra) => $this->marcarRechazada($otra, null, 'Esa hora quedó para otro apartamento.'));

        $this->avisar((int) $reserva->complex_id, (int) $reserva->complex_unit_id, 'reserva_confirmada',
            "Reserva confirmada: {$zona->name}, ".self::cuando($reserva).'.', $reserva);
    }

    private function marcarRechazada(ComplexAreaBooking $reserva, ?int $porQuien, ?string $motivo): void
    {
        $reserva->update([
            'status' => ComplexAreaBooking::RECHAZADA, 'decided_by' => $porQuien, 'decided_at' => now(), 'decision_note' => $motivo,
        ]);
        $zona = (string) ComplexArea::whereKey($reserva->complex_area_id)->value('name');
        $this->avisar((int) $reserva->complex_id, (int) $reserva->complex_unit_id, 'reserva_rechazada',
            "No aprobaron {$zona} para el ".self::cuando($reserva).'.'.($motivo ? " {$motivo}" : ''), $reserva);
    }

    private function avisarAlAdministrador(ComplexAreaBooking $reserva, ComplexArea $zona): void
    {
        $administradores = ComplexStaff::administradoresDe((int) $reserva->complex_id);
        if ($administradores !== []) {
            AvisarAlConjunto::dispatch($administradores, 'reserva_por_aprobar', "Piden {$zona->name} para el ".self::cuando($reserva).'.', [
                'complex_id' => (int) $reserva->complex_id, 'booking_id' => (int) $reserva->id,
            ])->afterCommit();
        }
    }

    private static function cuando(ComplexAreaBooking $reserva): string
    {
        $tz = (string) config('app.timezone');
        $inicio = $reserva->starts_at->copy()->setTimezone($tz);

        return $inicio->translatedFormat('j \d\e F').' de '.$inicio->format('g:i a').' a '
            .$reserva->ends_at->copy()->setTimezone($tz)->format('g:i a');
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $hacer
     * @return T
     */
    private function sinCruce(Closure $hacer): mixed
    {
        try {
            return DB::transaction($hacer);
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23P01') {
                throw new RuntimeException(self::CRUCE);
            }
            throw $e;
        }
    }

    public function cancelar(int $complexId, int $id, int $porQuien): ?ComplexAreaBooking
    {
        $reserva = ComplexAreaBooking::where('complex_id', $complexId)->whereKey($id)->first();
        if (! $reserva || ! in_array($reserva->status, ComplexAreaBooking::VIVAS, true)) {
            return $reserva;
        }

        $reserva->update(['status' => ComplexAreaBooking::CANCELADA, 'cancelled_by' => $porQuien, 'cancelled_at' => now()]);
        $zona = (string) ComplexArea::whereKey($reserva->complex_area_id)->value('name');
        $this->avisar($complexId, (int) $reserva->complex_unit_id, 'reserva_cancelada', "Se canceló la reserva de {$zona} del "
            .$reserva->starts_at->setTimezone(config('app.timezone'))->translatedFormat('j \d\e F').'.', $reserva);

        return $reserva;
    }

    private function avisar(int $complexId, int $unidad, string $tipo, string $mensaje, ComplexAreaBooking $reserva): void
    {
        $vecinos = VecinosDelConjunto::deLaUnidad($complexId, $unidad);
        if ($vecinos !== []) {
            AvisarAlConjunto::dispatch($vecinos, $tipo, $mensaje, ['complex_id' => $complexId, 'booking_id' => (int) $reserva->id])
                ->afterCommit();
        }
    }

    /** @return array<string, mixed> */
    public static function zonaParaElPanel(ComplexArea $z): array
    {
        return [
            'id' => (int) $z->id, 'name' => $z->name, 'capacity' => $z->capacity,
            'opens_at' => substr((string) $z->opens_at, 0, 5), 'closes_at' => substr((string) $z->closes_at, 0, 5),
            'weekdays' => $z->weekdays, 'slot_minutes' => $z->slot_minutes, 'rules' => $z->rules, 'is_active' => $z->is_active,
            'requires_approval' => $z->requires_approval,
        ];
    }
}
