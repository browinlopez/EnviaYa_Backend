<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexArea;
use App\Models\Conjunto\ComplexAreaBooking;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// Por ahora reserva la administración a nombre del apartamento; el vecino recibe el aviso.
final class ZonasComunes
{
    public const CRUCE = 'cruce';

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

        $zona->fill([
            'name' => trim((string) $datos['name']), 'capacity' => $datos['capacity'] ?? null,
            'opens_at' => $datos['opens_at'], 'closes_at' => $datos['closes_at'], 'slot_minutes' => (int) $datos['slot_minutes'],
            'rules' => $datos['rules'] ?? null, 'is_active' => (bool) ($datos['is_active'] ?? true),
        ])->save();

        return $zona;
    }

    /** @return list<array<string, mixed>> */
    public function reservas(int $complexId, CarbonInterface $desde, CarbonInterface $hasta, ?int $zonaId): array
    {
        return DB::table('complex_area_bookings as b')
            ->join('complex_areas as a', 'a.id', '=', 'b.complex_area_id')
            ->join('complex_units as u', 'u.id', '=', 'b.complex_unit_id')
            ->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->where('b.complex_id', $complexId)
            ->where('b.starts_at', '<', $hasta)->where('b.ends_at', '>', $desde)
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

        try {
            $reserva = DB::transaction(fn () => ComplexAreaBooking::create([
                'complex_area_id' => $zona->id, 'complex_id' => $complexId, 'complex_unit_id' => $unidad,
                'starts_at' => $inicio, 'ends_at' => $fin, 'status' => ComplexAreaBooking::CONFIRMADA,
                'note' => $datos['note'] ?? null, 'created_by' => $porQuien,
            ]));
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23P01') {
                throw new RuntimeException(self::CRUCE);
            }
            throw $e;
        }

        $this->avisar($complexId, $unidad, 'reserva_confirmada', "Reservaron {$zona->name} para tu apartamento el "
            .$inicio->translatedFormat('j \d\e F').' de '.$inicio->format('g:i a').' a '.$fin->format('g:i a').'.', $reserva);

        return $reserva;
    }

    public function cancelar(int $complexId, int $id, int $porQuien): ?ComplexAreaBooking
    {
        $reserva = ComplexAreaBooking::where('complex_id', $complexId)->whereKey($id)->first();
        if (! $reserva || $reserva->status === ComplexAreaBooking::CANCELADA) {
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
            'slot_minutes' => $z->slot_minutes, 'rules' => $z->rules, 'is_active' => $z->is_active,
        ];
    }
}
