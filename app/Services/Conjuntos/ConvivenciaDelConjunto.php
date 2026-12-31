<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexFine;
use App\Models\Conjunto\ComplexIncident;
use App\Models\Conjunto\ComplexStaff;
use App\Services\FotosDeCasos;
use App\Support\Like;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// La administración cuenta el hecho y el apartamento responde. La multa va en `MultasDelConjunto`.
final class ConvivenciaDelConjunto
{
    // Antes de estos días no se cierra sin haber oído al apartamento.
    public const DIAS_PARA_RESPONDER = 5;

    public const ANIOS_CERRADO = 2;

    public function __construct(
        private readonly FotosDeCasos $fotos,
        private readonly UnidadDelConjunto $unidades,
        private readonly CatalogoDelConjunto $catalogo,
        private readonly MultasDelConjunto $multas,
    ) {}

    /**
     * @param  array<string, mixed>  $datos
     * @param  list<UploadedFile>  $fotos
     * @return array{llamado: ComplexIncident, avisados: int}
     */
    public function registrar(int $complexId, int $quien, array $datos, array $fotos): array
    {
        if ($this->catalogo->torreInventada($complexId, $datos['tower'])) {
            throw new DomainException("La torre {$datos['tower']} no existe en el conjunto.");
        }
        if (! $this->catalogo->admite($complexId, $datos['tower'], $datos['apartment'])) {
            throw new DomainException('Ese apartamento no existe en esa torre.');
        }

        return DB::transaction(function () use ($complexId, $quien, $datos, $fotos) {
            // El consecutivo es por conjunto y año: sin el candado, dos llamados tomarían el mismo.
            DB::table('residential_complexes')->where('id', $complexId)->lockForUpdate()->first(['id']);
            $unidad = $this->unidades->buscarOCrear($complexId, $datos['tower'], $datos['apartment']);
            if ($unidad === null) {
                throw new DomainException('Escribe la torre y el apartamento.');
            }
            // El navegador la manda en UTC y Eloquent la guarda tal cual: quedaba 5 horas después.
            $cuando = Carbon::parse($datos['happened_at'])->setTimezone(config('app.timezone'));
            $llamado = ComplexIncident::create([
                'complex_id' => $complexId, 'complex_unit_id' => $unidad, 'code' => $this->siguienteCodigo($complexId),
                'category' => $datos['category'], 'subject' => trim((string) $datos['subject']),
                'description' => trim((string) $datos['description']), 'happened_at' => $cuando,
                'status' => ComplexIncident::ENVIADO, 'created_by' => $quien,
            ]);
            $this->fotos->guardar(FotosDeCasos::DE_CONVIVENCIA, $llamado->id, $fotos, $quien);

            return ['llamado' => $llamado, 'avisados' => $this->avisarAlApartamento($llamado, 'La administración te envió un llamado. Léelo y responde.')];
        });
    }

    /** @return list<array<string, mixed>> */
    public function delVecino(MiResidencia $r): array
    {
        return $this->suyos($r)->orderByDesc('id')->limit(50)->get()->map(fn (ComplexIncident $l) => self::resumen($l))->values()->all();
    }

    public function unoDelVecino(MiResidencia $r, int $id): ?ComplexIncident
    {
        return $this->suyos($r)->whereKey($id)->first();
    }

    public function respondeElVecino(MiResidencia $r, int $id, int $quien, string $texto): ?ComplexIncident
    {
        return DB::transaction(function () use ($r, $id, $quien, $texto) {
            $llamado = $this->suyos($r)->whereKey($id)->lockForUpdate()->first();
            if ($llamado === null) {
                return null;
            }
            $this->queSigaAbierto($llamado);
            $llamado->mensajes()->create(['user_id' => $quien, 'from_admin' => false, 'body' => trim($texto)]);
            $llamado->update(['status' => ComplexIncident::RESPONDIDO, 'answered_at' => $llamado->answered_at ?? now()]);

            $administradores = ComplexStaff::administradoresDe($r->complexId);
            if ($administradores !== []) {
                AvisarAlConjunto::dispatch($administradores, 'convivencia_respondida', "El apartamento {$r->apartamento} de la torre {$r->torre} respondió el llamado {$llamado->code}.", self::datos($llamado))->afterCommit();
            }

            return $llamado;
        });
    }

    public function escribeLaAdministracion(int $complexId, int $id, int $quien, string $texto): ?ComplexIncident
    {
        return $this->mover($complexId, $id, function (ComplexIncident $l) use ($quien, $texto) {
            $l->mensajes()->create(['user_id' => $quien, 'from_admin' => true, 'body' => trim($texto)]);
            $this->avisarAlApartamento($l, "La administración escribió en el llamado {$l->code}.");
        });
    }

    public function cerrar(int $complexId, int $id, string $conclusion): ?ComplexIncident
    {
        return $this->mover($complexId, $id, function (ComplexIncident $l) use ($conclusion) {
            $this->sinMultaEnProceso($l);
            $desde = $l->created_at->copy()->addDays(self::DIAS_PARA_RESPONDER);
            if ($l->answered_at === null && $desde->isFuture()) {
                throw new DomainException('El apartamento aún no ha respondido. Lo puedes cerrar desde el '.$desde->timezone('America/Bogota')->format('d/m/Y').'.');
            }
            $l->update(['status' => ComplexIncident::CERRADO, 'resolution' => trim($conclusion), 'closed_at' => now()]);
            $this->avisarAlApartamento($l, "El llamado {$l->code} se cerró. Mira cómo quedó.");
        });
    }

    // Se envió por error o al apartamento que no era: el vecino deja de verlo.
    public function anular(int $complexId, int $id, string $motivo): ?ComplexIncident
    {
        return $this->mover($complexId, $id, function (ComplexIncident $l) use ($motivo) {
            $this->sinMultaEnProceso($l);
            $l->update(['status' => ComplexIncident::ANULADO, 'resolution' => trim($motivo), 'closed_at' => now()]);
            $this->avisarAlApartamento($l, "La administración anuló el llamado {$l->code}. No tienes que hacer nada.");
        });
    }

    // Apela cualquiera de la casa, una vez.
    public function apela(MiResidencia $r, int $id, int $quien, string $texto): ?ComplexIncident
    {
        $llamado = $this->suyos($r)->whereKey($id)->first();
        if ($llamado !== null) {
            $this->multas->apelar($r, $llamado, $quien, trim($texto));
        }

        return $llamado;
    }

    public function uno(int $complexId, int $id): ?ComplexIncident
    {
        return ComplexIncident::where('complex_id', $complexId)->whereKey($id)->first();
    }

    /** @return array<string, mixed> */
    public function conversacion(ComplexIncident $l): array
    {
        return [
            'photos' => $this->fotos->de(FotosDeCasos::DE_CONVIVENCIA, $l->id),
            'fine' => $this->multas->ficha($l),
            'messages' => $l->mensajes()->get()->map(fn ($m) => [
                'id' => $m->id, 'from_admin' => $m->from_admin, 'body' => $m->body, 'created_at' => $m->created_at->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /** @param  array<string, mixed>  $f */
    public function bandeja(int $complexId, array $f): Builder
    {
        return DB::table('complex_incidents as l')
            ->join('complex_units as u', 'u.id', '=', 'l.complex_unit_id')->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->leftJoin('complex_fines as f', fn ($j) => $j->on('f.incident_id', '=', 'l.id')->where('f.status', '<>', ComplexFine::ANULADA))
            ->where('l.complex_id', $complexId)
            ->when($f['categoria'] ?? null, fn ($w, $x) => $w->where('l.category', $x))
            ->when($f['torre'] ?? null, fn ($w, $x) => $w->where('t.code', UnidadDelConjunto::codigoDeTorre((string) $x)))
            ->when($f['apartamento'] ?? null, fn ($w, $x) => $w->where('u.unit_code', UnidadDelConjunto::codigoDeApartamento((string) $x)))
            ->when(trim((string) ($f['busca'] ?? '')), function ($w, $texto) {
                $como = '%'.Like::escape($texto).'%';
                $w->where(fn ($o) => $o->whereRaw("l.code ILIKE ? ESCAPE '".Like::ESCAPE."'", [$como])
                    ->orWhereRaw("l.subject ILIKE ? ESCAPE '".Like::ESCAPE."'", [$como]));
            });
    }

    /** @return array<string, int> */
    public function cifras(Builder $bandeja): array
    {
        $por = (clone $bandeja)->groupBy('l.status')->selectRaw('l.status, count(*) as n')->pluck('n', 'status');

        return collect(ComplexIncident::ESTADOS)->mapWithKeys(fn ($e) => [$e => (int) ($por[$e] ?? 0)])->all();
    }

    /** @return list<array<string, mixed>> */
    public function filas(Builder $bandeja): array
    {
        // Primero lo que el apartamento ya contestó y espera a la administración.
        return $bandeja->orderByRaw("CASE WHEN f.status = 'apelada' THEN 0 ELSE 1 END, CASE l.status WHEN 'respondido' THEN 0 WHEN 'enviado' THEN 1 ELSE 2 END")->orderByDesc('l.id')
            ->get(['l.id', 'l.code', 'l.category', 'l.subject', 'l.status', 'l.happened_at', 'l.created_at', 'l.fine_warned_at', 'f.status as multa', 't.code as tower', 'u.unit_code'])
            ->map(fn ($l) => [
                'id' => (int) $l->id, 'code' => $l->code, 'category' => $l->category, 'subject' => $l->subject, 'status' => $l->status,
                'tower' => $l->tower, 'apartment' => $l->unit_code, 'may_fine' => $l->fine_warned_at !== null, 'fine_status' => $l->multa,
                'happened_at' => Carbon::parse($l->happened_at)->toIso8601String(), 'created_at' => Carbon::parse($l->created_at)->toIso8601String(),
            ])->values()->all();
    }

    // Comando diario: los mensajes se van con el llamado; las fotos ya se fueron a los 90 días.
    public function podar(): int
    {
        return ComplexIncident::whereNotNull('closed_at')->where('closed_at', '<', now()->subYears(self::ANIOS_CERRADO))->toBase()->delete();
    }

    /** @return array<string, mixed> */
    public static function resumen(ComplexIncident $l): array
    {
        return [
            'id' => $l->id, 'code' => $l->code, 'category' => $l->category, 'subject' => $l->subject, 'description' => $l->description,
            'status' => $l->status, 'resolution' => $l->resolution,
            'fine_rule' => $l->fine_rule, 'fine_answer_until' => $l->fine_answer_until?->toIso8601String(),
            'happened_at' => $l->happened_at->toIso8601String(), 'created_at' => $l->created_at->toIso8601String(),
            'can_close_at' => $l->answered_at === null ? $l->created_at->copy()->addDays(self::DIAS_PARA_RESPONDER)->toIso8601String() : null,
        ];
    }

    // Lo del apartamento desde que vive ahí: quien llega no ve los llamados de quien se fue.
    /** @return \Illuminate\Database\Eloquent\Builder<ComplexIncident> */
    private function suyos(MiResidencia $r): \Illuminate\Database\Eloquent\Builder
    {
        return ComplexIncident::where('complex_id', $r->complexId)->where('complex_unit_id', $r->unidadId)
            ->where('status', '<>', ComplexIncident::ANULADO)->where('created_at', '>=', $r->desde);
    }

    /** @param  callable(ComplexIncident): void  $hacer */
    private function mover(int $complexId, int $id, callable $hacer): ?ComplexIncident
    {
        return DB::transaction(function () use ($complexId, $id, $hacer) {
            $llamado = ComplexIncident::where('complex_id', $complexId)->whereKey($id)->lockForUpdate()->first();
            if ($llamado === null) {
                return null;
            }
            $this->queSigaAbierto($llamado);
            $hacer($llamado);

            return $llamado;
        });
    }

    private function sinMultaEnProceso(ComplexIncident $l): void
    {
        if (in_array($this->multas->de($l)?->status, ComplexFine::EN_PROCESO, true)) {
            throw new DomainException('Este llamado tiene una multa en proceso. Se cierra solo cuando quede en firme o la revoquen.');
        }
    }

    private function queSigaAbierto(ComplexIncident $l): void
    {
        if (! in_array($l->status, ComplexIncident::ABIERTOS, true)) {
            throw new DomainException('Este llamado ya terminó y no recibe más mensajes.');
        }
    }

    private function siguienteCodigo(int $complexId): string
    {
        $prefijo = 'CONV-'.now()->year.'-';
        $ultimo = (string) ComplexIncident::where('complex_id', $complexId)->where('code', 'like', "{$prefijo}%")
            ->orderByRaw('length(code) desc')->orderByDesc('code')->value('code');

        return $prefijo.str_pad((string) ((int) substr($ultimo, strlen($prefijo)) + 1), 4, '0', STR_PAD_LEFT);
    }

    // El aviso no dice de qué se trata: sale en la pantalla bloqueada de cualquiera de la casa.
    private function avisarAlApartamento(ComplexIncident $l, string $mensaje): int
    {
        $vecinos = VecinosDelConjunto::deLaUnidad($l->complex_id, $l->complex_unit_id);
        if ($vecinos !== []) {
            AvisarAlConjunto::dispatch($vecinos, 'convivencia', $mensaje, self::datos($l))->afterCommit();
        }

        return count($vecinos);
    }

    /** @return array<string, int> */
    private static function datos(ComplexIncident $l): array
    {
        return ['complex_id' => $l->complex_id, 'incident_id' => $l->id];
    }
}
