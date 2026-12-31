<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexMove;
use App\Models\Conjunto\ComplexMoveSetting;
use App\Models\Conjunto\ComplexStaff;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Turnos de trasteo. Cuántos caben a la vez y cuántos por apartamento lo decide el conjunto.
final class MudanzasDelConjunto
{
    public const CRUCE = 'cruce';

    // No es una regla del conjunto: solo hasta dónde llega el calendario.
    public const DIAS_POR_DELANTE = 365;

    public const DIAS_DE_PLACA = 90;

    public function __construct(private readonly UnidadDelConjunto $unidades) {}

    public function ajustes(int $complexId, bool $conCandado = false): ComplexMoveSetting
    {
        DB::table('complex_move_settings')->insertOrIgnore(['complex_id' => $complexId]);

        return ComplexMoveSetting::whereKey($complexId)->when($conCandado, fn ($q) => $q->lockForUpdate())->firstOrFail();
    }

    /** @param  array<string, mixed>  $datos */
    public function guardarAjustes(int $complexId, array $datos): ComplexMoveSetting
    {
        $a = $this->ajustes($complexId);
        $dias = array_values(array_unique(array_map('intval', $datos['weekdays'])));
        sort($dias);
        $a->update([...$datos, 'weekdays' => $dias]);

        return $a;
    }

    /** @return list<array{starts_at: string, ends_at: string, libre: bool}> */
    public function franjas(int $complexId, CarbonInterface $dia): array
    {
        $a = $this->ajustes($complexId);
        $dia = Carbon::instance($dia)->setTimezone((string) config('app.timezone'));
        if (! in_array($dia->isoWeekday(), $a->weekdays, true)) {
            return [];
        }

        $abre = $dia->copy()->setTimeFromTimeString($a->opens_at);
        $cierra = $dia->copy()->setTimeFromTimeString($a->closes_at);
        $ocupadas = ComplexMove::where('complex_id', $complexId)->where('status', ComplexMove::CONFIRMADA)
            ->where('starts_at', '<', $cierra)->where('ends_at', '>', $abre)->get(['starts_at', 'ends_at']);
        $limite = now()->addDays(self::DIAS_POR_DELANTE)->endOfDay();

        $franjas = [];
        for ($i = $abre->copy(); ($f = $i->copy()->addMinutes($a->slot_minutes))->lte($cierra); $i = $f) {
            $franjas[] = [
                'starts_at' => $i->toIso8601String(), 'ends_at' => $f->toIso8601String(),
                'libre' => $i->isFuture() && $i->lte($limite)
                    && $ocupadas->filter(fn ($o) => $o->starts_at->lt($f) && $o->ends_at->gt($i))->count() < $a->max_at_once,
            ];
        }

        return $franjas;
    }

    /** @param  array<string, mixed>  $datos */
    public function pide(MiResidencia $r, int $quien, array $datos): ComplexMove
    {
        return DB::transaction(function () use ($r, $quien, $datos) {
            $a = $this->ajustes($r->complexId, true);
            $vivas = ComplexMove::where('complex_unit_id', $r->unidadId)->whereIn('status', ComplexMove::VIVAS)->where('starts_at', '>', now())->get();
            if ($vivas->contains(fn (ComplexMove $m) => $m->starts_at->equalTo(Carbon::parse((string) $datos['starts_at'])))) {
                throw new DomainException('Tu apartamento ya pidió ese turno.');
            }
            if ($vivas->count() >= $a->max_per_unit) {
                throw new DomainException($a->max_per_unit === 1
                    ? 'Tu apartamento ya tiene una mudanza pendiente. Cancélala para pedir otra.'
                    : "Tu apartamento ya tiene {$a->max_per_unit} mudanzas pendientes. Cancela una para pedir otra.");
            }

            return $this->crear($a, $r->unidadId, $quien, $datos, $a->requires_approval ? ComplexMove::PENDIENTE : ComplexMove::CONFIRMADA);
        });
    }

    // La administración la anota a nombre del apartamento: llega gente que aún no usa la app.
    /** @param  array<string, mixed>  $datos */
    public function programa(int $complexId, int $quien, array $datos): ComplexMove
    {
        return DB::transaction(function () use ($complexId, $quien, $datos) {
            $a = $this->ajustes($complexId, true);
            $unidad = $this->unidades->buscarOCrear($complexId, $datos['tower'], $datos['apartment']);
            if ($unidad === null) {
                throw new DomainException('Escribe la torre y el apartamento de la mudanza.');
            }

            return $this->crear($a, $unidad, $quien, $datos, ComplexMove::CONFIRMADA);
        });
    }

    public function aprueba(int $complexId, int $id, int $quien): ?ComplexMove
    {
        return DB::transaction(function () use ($complexId, $id, $quien) {
            // Primero el candado del conjunto: dos aprobaciones a la vez pasan de a una.
            $a = $this->ajustes($complexId, true);
            $m = $this->pendiente($complexId, $id);
            if (! $m) {
                return null;
            }
            if ($m->starts_at->isPast()) {
                throw new DomainException('Ese turno ya pasó.');
            }
            if ($this->estaLleno($m, $a)) {
                throw new DomainException(self::CRUCE);
            }
            $m->update(['status' => ComplexMove::CONFIRMADA, 'decided_by' => $quien, 'decided_at' => now()]);
            $this->alConfirmar($m, $a);

            return $m;
        });
    }

    public function rechaza(int $complexId, int $id, int $quien, ?string $motivo): ?ComplexMove
    {
        return DB::transaction(function () use ($complexId, $id, $quien, $motivo) {
            $this->ajustes($complexId, true);
            $m = $this->pendiente($complexId, $id);
            if ($m) {
                $this->marcarRechazada($m, $quien, $motivo);
            }

            return $m;
        });
    }

    // Con unidad es el vecino: solo la suya. La que ya empezó no se cancela.
    public function cancela(int $complexId, int $id, int $quien, ?MiResidencia $r = null): ?ComplexMove
    {
        return DB::transaction(function () use ($complexId, $id, $quien, $r) {
            $m = ComplexMove::where('complex_id', $complexId)->whereKey($id)
                ->when($r, fn ($q) => $q->where('complex_unit_id', $r->unidadId)->where('created_at', '>=', $r->desde))->lockForUpdate()->first();
            if (! $m) {
                return null;
            }
            if ($m->starts_at->isPast() || ! in_array($m->status, ComplexMove::VIVAS, true)) {
                throw new DomainException('Esa mudanza ya no se puede cancelar.');
            }
            $m->update(['status' => ComplexMove::CANCELADA, 'cancelled_by' => $quien, 'cancelled_at' => now()]);
            $this->avisar($m, 'mudanza_cancelada', 'Se canceló la mudanza del '.self::cuando($m).'.');

            return $m;
        });
    }

    /**
     * @param  list<string>  $estados
     * @return list<array<string, mixed>>
     */
    public function lista(int $complexId, CarbonInterface $desde, CarbonInterface $hasta, array $estados): array
    {
        return DB::table('complex_moves as m')
            ->join('complex_units as u', 'u.id', '=', 'm.complex_unit_id')->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->where('m.complex_id', $complexId)->where('m.starts_at', '<', $hasta)->where('m.ends_at', '>', $desde)
            ->whereIn('m.status', $estados)->orderBy('m.starts_at')->orderBy('m.id')->limit(500)
            ->get(['m.*', 't.code as tower', 'u.unit_code'])
            ->map(fn ($m) => [
                'id' => (int) $m->id, 'tower' => $m->tower, 'apartment' => $m->unit_code, 'direction' => $m->direction,
                'starts_at' => Carbon::parse($m->starts_at)->toIso8601String(), 'ends_at' => Carbon::parse($m->ends_at)->toIso8601String(),
                'plate' => $m->plate, 'note' => $m->note, 'status' => $m->status,
            ])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    public function delVecino(MiResidencia $r): array
    {
        return ComplexMove::where('complex_id', $r->complexId)->where('complex_unit_id', $r->unidadId)->where('created_at', '>=', $r->desde)
            ->orderByDesc('starts_at')->limit(30)->get()
            ->map(fn (ComplexMove $m) => [
                'id' => $m->id, 'direction' => $m->direction, 'starts_at' => $m->starts_at->toIso8601String(),
                'ends_at' => $m->ends_at->toIso8601String(), 'plate' => $m->plate, 'note' => $m->note, 'status' => $m->status,
                'decision_note' => $m->decision_note,
                'cancelable' => $m->starts_at->isFuture() && in_array($m->status, ComplexMove::VIVAS, true),
            ])->values()->all();
    }

    // La placa solo sirve el día del trasteo; lo llama el comando diario.
    public function olvidarPlacas(): int
    {
        return DB::table('complex_moves')->whereNotNull('plate')->where('ends_at', '<', now()->subDays(self::DIAS_DE_PLACA))->update(['plate' => null]);
    }

    /** @return array<string, mixed> */
    public static function ajustesParaElPanel(ComplexMoveSetting $a): array
    {
        return [
            'weekdays' => $a->weekdays, 'opens_at' => substr($a->opens_at, 0, 5), 'closes_at' => substr($a->closes_at, 0, 5),
            'slot_minutes' => $a->slot_minutes, 'max_at_once' => $a->max_at_once, 'max_per_unit' => $a->max_per_unit, 'requires_approval' => $a->requires_approval, 'rules' => $a->rules,
        ];
    }

    /** @param  array<string, mixed>  $datos */
    private function crear(ComplexMoveSetting $a, int $unidad, int $quien, array $datos, string $estado): ComplexMove
    {
        $inicio = Carbon::parse((string) $datos['starts_at'])->setTimezone((string) config('app.timezone'));
        $franja = collect($this->franjas($a->complex_id, $inicio))->first(fn ($f) => Carbon::parse($f['starts_at'])->equalTo($inicio));
        if ($franja === null) {
            throw new DomainException('Escoge uno de los turnos de la lista.');
        }
        if (! $franja['libre']) {
            throw new DomainException($inicio->isFuture() && $inicio->lte(now()->addDays(self::DIAS_POR_DELANTE)->endOfDay())
                ? self::CRUCE : 'Escoge un día entre hoy y un año.');
        }

        $placa = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($datos['plate'] ?? '')));
        $m = ComplexMove::create([
            'complex_id' => $a->complex_id, 'complex_unit_id' => $unidad, 'direction' => $datos['direction'],
            'starts_at' => $inicio, 'ends_at' => Carbon::parse($franja['ends_at']), 'plate' => $placa ?: null,
            'note' => trim((string) ($datos['note'] ?? '')) ?: null, 'status' => $estado, 'created_by' => $quien,
        ]);
        $estado === ComplexMove::CONFIRMADA ? $this->alConfirmar($m, $a) : $this->avisarAlAdministrador($m);

        return $m;
    }

    private function pendiente(int $complexId, int $id): ?ComplexMove
    {
        $m = ComplexMove::where('complex_id', $complexId)->whereKey($id)->lockForUpdate()->first();
        if ($m && $m->status !== ComplexMove::PENDIENTE) {
            throw new DomainException('Esa solicitud ya se respondió o el vecino la canceló.');
        }

        return $m;
    }

    /** @return Collection<int, ComplexMove> */
    private function cruza(ComplexMove $m): Collection
    {
        return ComplexMove::where('complex_id', $m->complex_id)->whereIn('status', ComplexMove::VIVAS)->whereKeyNot($m->id)
            ->where('starts_at', '<', $m->ends_at)->where('ends_at', '>', $m->starts_at)->lockForUpdate()->get();
    }

    private function estaLleno(ComplexMove $m, ComplexMoveSetting $a): bool
    {
        return $this->cruza($m)->where('status', ComplexMove::CONFIRMADA)->count() >= $a->max_at_once;
    }

    // Solo se rechazan las que ya no caben; mientras quede cupo, las demás siguen esperando.
    private function alConfirmar(ComplexMove $m, ComplexMoveSetting $a): void
    {
        $this->cruza($m)->where('status', ComplexMove::PENDIENTE)
            ->filter(fn (ComplexMove $otra) => $this->estaLleno($otra, $a))
            ->each(fn (ComplexMove $otra) => $this->marcarRechazada($otra, null, 'Ese turno quedó para otro apartamento.'));
        $this->avisar($m, 'mudanza_confirmada', 'Mudanza confirmada: '.self::cuando($m).'.');
    }

    private function marcarRechazada(ComplexMove $m, ?int $quien, ?string $motivo): void
    {
        $m->update(['status' => ComplexMove::RECHAZADA, 'decided_by' => $quien, 'decided_at' => now(), 'decision_note' => $motivo]);
        $this->avisar($m, 'mudanza_rechazada', 'No aprobaron la mudanza del '.self::cuando($m).'.'.($motivo ? " {$motivo}" : ''));
    }

    private function avisar(ComplexMove $m, string $tipo, string $mensaje): void
    {
        $vecinos = VecinosDelConjunto::deLaUnidad($m->complex_id, $m->complex_unit_id);
        if ($vecinos !== []) {
            AvisarAlConjunto::dispatch($vecinos, $tipo, $mensaje, ['complex_id' => $m->complex_id, 'move_id' => $m->id])->afterCommit();
        }
    }

    private function avisarAlAdministrador(ComplexMove $m): void
    {
        $administradores = ComplexStaff::administradoresDe($m->complex_id);
        if ($administradores !== []) {
            AvisarAlConjunto::dispatch($administradores, 'mudanza_por_aprobar', 'Piden una mudanza para el '.self::cuando($m).'.', [
                'complex_id' => $m->complex_id, 'move_id' => $m->id,
            ])->afterCommit();
        }
    }

    private static function cuando(ComplexMove $m): string
    {
        $tz = (string) config('app.timezone');
        $inicio = $m->starts_at->copy()->setTimezone($tz);

        return $inicio->translatedFormat('j \d\e F').' de '.$inicio->format('g:i a').' a '.$m->ends_at->copy()->setTimezone($tz)->format('g:i a');
    }
}
