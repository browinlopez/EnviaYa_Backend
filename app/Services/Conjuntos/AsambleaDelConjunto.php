<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexAssembly;
use App\Models\Conjunto\ComplexAssemblyProxy;
use App\Models\Conjunto\ComplexAssemblyQuestion;
use App\Models\Conjunto\ComplexAssemblySetting;
use App\Services\FotosDeCasos;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

// La asamblea del lado de la administración: citar, contar quiénes llegaron y cerrar.
final class AsambleaDelConjunto
{
    public const TOPE_DE_DOCUMENTOS = 5;

    public function __construct(
        private readonly CoeficientesDelConjunto $coeficientes,
        private readonly CarteraDelConjunto $cartera,
        private readonly ModulosDelConjunto $modulos,
        private readonly VotacionesDeLaAsamblea $votaciones,
        private readonly FotosDeCasos $archivos,
    ) {}

    /** @return array<string, mixed> */
    public function lista(int $complexId): array
    {
        return [
            'data' => ComplexAssembly::where('complex_id', $complexId)->orderByDesc('starts_at')->limit(60)->get()->map(fn ($a) => self::ficha($a))->all(),
            'ajustes' => ComplexAssemblySetting::de($complexId)->ficha(),
            'coeficientes' => $this->coeficientes->resumen($complexId),
        ];
    }

    /** @return array<string, mixed>|null */
    public function uno(int $complexId, int $id): ?array
    {
        $a = ComplexAssembly::where('complex_id', $complexId)->whereKey($id)->first();
        if ($a === null) {
            return null;
        }
        $van = DB::table('complex_assembly_units')->where('assembly_id', $id)->selectRaw('count(*) filter (where will_attend) as si, count(*) filter (where not will_attend) as no')->first();

        return self::ficha($a) + [
            'agenda' => $a->agenda, 'link' => $a->link, 'cancel_reason' => $a->cancel_reason,
            'documentos' => $this->archivos->conTipo(FotosDeCasos::DE_UNA_ASAMBLEA, $id),
            'acta' => $this->archivos->conTipo(FotosDeCasos::ACTA, $id)[0] ?? null,
            'quorum' => self::quorum($a), 'van' => (int) $van->si, 'no_van' => (int) $van->no,
            'poderes' => $this->poderes($id),
            'votaciones' => ComplexAssemblyQuestion::where('assembly_id', $id)->orderBy('id')->get()->map(fn ($q) => $this->votaciones->ficha($q))->all(),
        ];
    }

    /** @param  array<string, mixed>  $datos */
    public function guardarAjustes(int $complexId, array $datos): void
    {
        ComplexAssemblySetting::de($complexId)->fill($datos)->save();
    }

    // Avisa, no impide: el plazo depende del tipo de asamblea y del reglamento.
    public function citadaConPocosDias(ComplexAssembly $a): bool
    {
        return $a->created_at->copy()->startOfDay()->addDays(ComplexAssemblySetting::de($a->complex_id)->notice_days)->gt($a->starts_at);
    }

    /**
     * @param  array<string, mixed>  $datos
     * @param  list<UploadedFile>  $documentos
     */
    public function citar(int $complexId, int $quien, array $datos, array $documentos): ComplexAssembly
    {
        return DB::transaction(function () use ($complexId, $quien, $datos, $documentos) {
            $a = ComplexAssembly::create(self::limpios($datos) + ['complex_id' => $complexId, 'created_by' => $quien]);
            $this->archivos->guardar(FotosDeCasos::DE_UNA_ASAMBLEA, $a->id, $documentos, $quien);
            $this->avisarATodos($a, "Citación a asamblea: {$a->title}. Es ".self::cuando($a).'.');

            return $a;
        });
    }

    /** @param  array<string, mixed>  $datos */
    public function cambiar(int $complexId, int $id, array $datos): ?ComplexAssembly
    {
        return $this->con($complexId, $id, [ComplexAssembly::CITADA], function (ComplexAssembly $a) use ($datos) {
            $a->fill(self::limpios($datos));
            if ($a->isDirty(['starts_at', 'place', 'link', 'mode', 'agenda'])) {
                $a->save();
                $this->avisarATodos($a, "Cambió la citación de «{$a->title}». Es ".self::cuando($a).'.');
            }
            $a->save();
        });
    }

    /** @param  list<UploadedFile>  $documentos */
    public function agregarDocumentos(int $complexId, int $id, int $quien, array $documentos): ?ComplexAssembly
    {
        return $this->con($complexId, $id, [ComplexAssembly::CITADA, ComplexAssembly::EN_CURSO], function (ComplexAssembly $a) use ($quien, $documentos) {
            if (count($this->archivos->conTipo(FotosDeCasos::DE_UNA_ASAMBLEA, $a->id)) + count($documentos) > self::TOPE_DE_DOCUMENTOS) {
                throw new DomainException('Caben hasta '.self::TOPE_DE_DOCUMENTOS.' documentos por asamblea.');
            }
            $this->archivos->guardar(FotosDeCasos::DE_UNA_ASAMBLEA, $a->id, $documentos, $quien);
        });
    }

    public function cancelar(int $complexId, int $id, string $motivo): ?ComplexAssembly
    {
        return $this->con($complexId, $id, [ComplexAssembly::CITADA], function (ComplexAssembly $a) use ($motivo) {
            $a->update(['status' => ComplexAssembly::CANCELADA, 'cancel_reason' => $motivo]);
            $this->avisarATodos($a, "Se canceló la asamblea «{$a->title}». Mira el motivo.");
        });
    }

    // Aquí queda fija la lista de apartamentos con su coeficiente y si pueden votar.
    public function empezar(int $complexId, int $id): ?ComplexAssembly
    {
        return $this->con($complexId, $id, [ComplexAssembly::CITADA], function (ComplexAssembly $a) use ($complexId) {
            if ($a->starts_at->gt(now()->addHours(3))) {
                throw new DomainException('Falta mucho para la hora citada. La puedes abrir desde 3 horas antes.');
            }
            $filas = DB::table('complex_unit_coefficients')->where('complex_id', $complexId)->get(['complex_unit_id', 'coefficient']);
            if ($filas->isEmpty()) {
                throw new DomainException('Carga primero los coeficientes: sin ellos no se puede contar el quórum.');
            }
            $ajustes = ComplexAssemblySetting::de($complexId);
            $enMora = $ajustes->debtors_vote || ! $this->modulos->prendido($complexId, ModulosDelConjunto::CARTERA)
                ? [] : array_filter($this->cartera->saldos($complexId), fn ($s) => $s > 0);
            foreach ($filas->chunk(500) as $grupo) {
                DB::table('complex_assembly_units')->upsert($grupo->map(fn ($f) => [
                    'assembly_id' => $a->id, 'complex_unit_id' => $f->complex_unit_id, 'coefficient' => $f->coefficient,
                    'may_vote' => ! isset($enMora[(int) $f->complex_unit_id]), 'created_at' => now(), 'updated_at' => now(),
                ])->values()->all(), ['assembly_id', 'complex_unit_id'], ['coefficient', 'may_vote', 'updated_at']);
            }
            $a->update(['status' => ComplexAssembly::EN_CURSO, 'started_at' => now(), 'quorum_percent' => $ajustes->quorum_percent]);
            $this->avisarATodos($a, "Empezó la asamblea «{$a->title}». Entra a la app y marca que llegaste.");
        });
    }

    public function terminar(int $complexId, int $id): ?ComplexAssembly
    {
        return $this->con($complexId, $id, [ComplexAssembly::EN_CURSO], function (ComplexAssembly $a) {
            if (ComplexAssemblyQuestion::where('assembly_id', $a->id)->where('status', ComplexAssemblyQuestion::ABIERTA)->exists()) {
                throw new DomainException('Hay una votación abierta. Ciérrala antes de terminar.');
            }
            $a->update(['status' => ComplexAssembly::TERMINADA, 'ended_at' => now()]);
        });
    }

    /** @param  array{tower: string, apartment: string, present: bool, representative?: string|null}  $datos */
    public function anotarAsistencia(int $complexId, int $id, array $datos): ?ComplexAssembly
    {
        return $this->con($complexId, $id, [ComplexAssembly::EN_CURSO], function (ComplexAssembly $a) use ($datos) {
            $unidad = $this->apartamentos($a->id)->where('t.code', UnidadDelConjunto::codigoDeTorre($datos['tower']))
                ->where('u.unit_code', UnidadDelConjunto::codigoDeApartamento($datos['apartment']))->whereNotNull('x.coefficient')->value('x.complex_unit_id');
            if ($unidad === null) {
                throw new DomainException('Ese apartamento no tenía coeficiente cuando empezó la asamblea.');
            }
            self::marcar($a->id, (int) $unidad, (bool) $datos['present'], $datos['representative'] ?? null);
        });
    }

    public static function marcar(int $asamblea, int $unidad, bool $presente, ?string $quien): void
    {
        $fila = DB::table('complex_assembly_units')->where('assembly_id', $asamblea)->where('complex_unit_id', $unidad)->whereNotNull('coefficient');
        // La primera llegada se conserva aunque salga y vuelva.
        $fila->update($presente
            ? ['present_at' => DB::raw('coalesce(present_at, now())'), 'left_at' => null, 'updated_at' => now()] + ($quien === null ? [] : ['representative' => $quien])
            : ['left_at' => DB::raw('case when present_at is null then null else now() end'), 'updated_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    public function quienesEstan(int $complexId, int $id, array $f): ?array
    {
        if (! ComplexAssembly::where('complex_id', $complexId)->whereKey($id)->exists()) {
            return null;
        }
        [$pagina, $porPagina] = [(int) ($f['pagina'] ?? 1), (int) ($f['por_pagina'] ?? 50)];
        $q = $this->apartamentos($id)
            ->when($f['torre'] ?? null, fn ($w, $x) => $w->where('t.code', UnidadDelConjunto::codigoDeTorre((string) $x)))
            ->when($f['apartamento'] ?? null, fn ($w, $x) => $w->where('u.unit_code', UnidadDelConjunto::codigoDeApartamento((string) $x)))
            ->when($f['presentes'] ?? false, fn ($w) => $w->whereNotNull('x.present_at')->whereNull('x.left_at'));
        $total = (clone $q)->count();

        return [
            'data' => $q->orderByRaw('length(t.code), t.code, length(u.unit_code), u.unit_code')->forPage($pagina, $porPagina)->get(['x.*', 't.code', 'u.unit_code'])->map(fn ($x) => [
                'unit_id' => (int) $x->complex_unit_id, 'tower' => $x->code, 'apartment' => $x->unit_code, 'coefficient' => $x->coefficient === null ? null : (float) $x->coefficient,
                'may_vote' => (bool) $x->may_vote, 'will_attend' => $x->will_attend, 'present' => $x->present_at !== null && $x->left_at === null, 'representative' => $x->representative,
            ])->all(),
            'meta' => ['page' => $pagina, 'per_page' => $porPagina, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $porPagina))],
        ];
    }

    public function decidirPoder(int $complexId, int $id, int $poderId, int $quien, bool $aprueba, ?string $motivo): ?ComplexAssembly
    {
        return $this->con($complexId, $id, [ComplexAssembly::CITADA, ComplexAssembly::EN_CURSO], function (ComplexAssembly $a) use ($poderId, $quien, $aprueba, $motivo) {
            $p = ComplexAssemblyProxy::where('assembly_id', $a->id)->whereKey($poderId)->first();
            if ($p === null || $p->status !== ComplexAssemblyProxy::POR_APROBAR) {
                throw new DomainException('Ese poder ya no está por aprobar. Actualiza la página.');
            }
            $tope = ComplexAssemblySetting::de($a->complex_id)->proxies_per_person;
            $lleva = ComplexAssemblyProxy::where('assembly_id', $a->id)->where('status', ComplexAssemblyProxy::APROBADO)->where('proxy_document', $p->proxy_document)->count();
            if ($aprueba && $tope !== null && $lleva >= $tope) {
                throw new DomainException("{$p->proxy_name} ya tiene {$lleva} ".($lleva === 1 ? 'poder' : 'poderes').', que es el tope de tu conjunto.');
            }
            $p->update(['status' => $aprueba ? ComplexAssemblyProxy::APROBADO : ComplexAssemblyProxy::RECHAZADO, 'decision_note' => $motivo, 'decided_by' => $quien, 'decided_at' => now()]);
            $this->avisar($a, PropietariosDelConjunto::deLaUnidad($a->complex_id, $p->complex_unit_id), $aprueba
                ? 'La administración aprobó tu poder para la asamblea.' : 'La administración no aprobó tu poder para la asamblea. Mira el motivo.');
            if ($aprueba && $p->proxy_user_id !== null) {
                $this->avisar($a, [$p->proxy_user_id], 'Te dieron un poder para la asamblea. Puedes votar por ese apartamento desde la app.');
            }
        });
    }

    // La firmada reemplaza a la anterior: solo vale la última.
    public function publicarActa(int $complexId, int $id, int $quien, UploadedFile $acta): ?ComplexAssembly
    {
        return $this->con($complexId, $id, [ComplexAssembly::TERMINADA], function (ComplexAssembly $a) use ($quien, $acta) {
            $viejas = $this->archivos->llaves(FotosDeCasos::ACTA, $a->id);
            $this->archivos->guardar(FotosDeCasos::ACTA, $a->id, [$acta], $quien);
            $this->archivos->quitar($viejas);
            $a->update(['minutes_published_at' => now()]);
            $this->avisarATodos($a, "Ya puedes leer el acta de «{$a->title}».");
        });
    }

    /** @return array<string, mixed>|null */
    public function paraElActa(int $complexId, int $id): ?array
    {
        $a = ComplexAssembly::where('complex_id', $complexId)->whereKey($id)->first();
        if ($a === null) {
            return null;
        }
        if ($a->status !== ComplexAssembly::TERMINADA) {
            throw new DomainException('El borrador del acta sale cuando termina la asamblea.');
        }

        return [
            'asamblea' => $a, 'conjunto' => DB::table('residential_complexes')->where('id', $complexId)->first(), 'quorum' => self::quorum($a),
            'asistentes' => $this->apartamentos($id)->whereNotNull('x.present_at')->orderByRaw('length(t.code), t.code, length(u.unit_code), u.unit_code')
                ->get(['t.code', 'u.unit_code', 'x.coefficient', 'x.representative', 'x.left_at'])->all(),
            'poderes' => collect($this->poderes($id))->where('status', ComplexAssemblyProxy::APROBADO)->values()->all(),
            'votaciones' => ComplexAssemblyQuestion::where('assembly_id', $id)->whereIn('status', [ComplexAssemblyQuestion::CERRADA, ComplexAssemblyQuestion::ANULADA])
                ->orderBy('opened_at')->orderBy('id')->get()->map(fn ($q) => $this->votaciones->ficha($q))->all(),
        ];
    }

    // La cédula del apoderado solo servía para la reunión. El acta se queda.
    public function podar(): int
    {
        return ComplexAssemblyProxy::whereNotNull('proxy_document')
            ->whereIn('assembly_id', ComplexAssembly::where('starts_at', '<', now()->subYear())->select('id'))->update(['proxy_document' => null]);
    }

    /** @return array<string, mixed>|null */
    public static function quorum(ComplexAssembly $a): ?array
    {
        if ($a->started_at === null) {
            return null;
        }
        $t = DB::table('complex_assembly_units')->where('assembly_id', $a->id)->whereNotNull('coefficient')
            ->selectRaw('count(*) as todos, sum(coefficient) as total, count(*) filter (where present_at is not null and left_at is null) as presentes,
                coalesce(sum(coefficient) filter (where present_at is not null and left_at is null), 0) as peso')->first();
        $porcentaje = self::porcentaje((float) $t->peso, (float) $t->total);

        return [
            'presentes' => (int) $t->presentes, 'apartamentos' => (int) $t->todos, 'porcentaje' => $porcentaje, 'pide' => (float) $a->quorum_percent,
            // En segunda convocatoria se decide con los que lleguen.
            'hay' => $t->presentes > 0 && ($a->second_call || self::alcanza($porcentaje, (float) $a->quorum_percent)),
        ];
    }

    public static function porcentaje(float $parte, float $todo): float
    {
        return $todo <= 0 ? 0.0 : round($parte / $todo * 100, 4);
    }

    // 50 es «la mitad más uno»: exactamente la mitad no alcanza. Con 70 basta llegar a 70.
    public static function alcanza(float $porcentaje, float $pide): bool
    {
        return $pide === 50.0 ? $porcentaje > 50.0 : $porcentaje >= $pide;
    }

    /** @return array<string, mixed> */
    public static function ficha(ComplexAssembly $a): array
    {
        return [
            'id' => $a->id, 'title' => $a->title, 'kind' => $a->kind, 'mode' => $a->mode, 'second_call' => $a->second_call, 'starts_at' => $a->starts_at->toIso8601String(),
            'place' => $a->place, 'status' => $a->status, 'started_at' => $a->started_at?->toIso8601String(), 'ended_at' => $a->ended_at?->toIso8601String(),
            'acta_publicada' => $a->minutes_published_at?->toIso8601String(),
        ];
    }

    /** @param  list<int>  $quienes */
    public function avisar(ComplexAssembly $a, array $quienes, string $mensaje, string $tipo = 'asamblea'): void
    {
        if ($quienes !== []) {
            AvisarAlConjunto::dispatch($quienes, $tipo, $mensaje, ['complex_id' => $a->complex_id, 'assembly_id' => $a->id])->afterCommit();
        }
    }

    // Los dueños y, si ya hay poderes aprobados, sus apoderados.
    /** @return list<int> */
    public static function losQueParticipan(ComplexAssembly $a): array
    {
        $apoderados = ComplexAssemblyProxy::where('assembly_id', $a->id)->where('status', ComplexAssemblyProxy::APROBADO)->whereNotNull('proxy_user_id')->pluck('proxy_user_id');

        return array_values(array_unique([...PropietariosDelConjunto::de($a->complex_id), ...$apoderados->map(fn ($id) => (int) $id)->all()]));
    }

    public static function cuando(ComplexAssembly $a): string
    {
        $h = CarbonImmutable::instance($a->starts_at)->setTimezone((string) config('app.timezone'))->locale('es');

        return 'el '.$h->isoFormat('dddd D [de] MMMM').' a las '.$h->format('g:i').($h->hour < 12 ? ' a. m.' : ' p. m.');
    }

    private function avisarATodos(ComplexAssembly $a, string $mensaje): void
    {
        $this->avisar($a, self::losQueParticipan($a), $mensaje);
    }

    /** @return list<array<string, mixed>> */
    private function poderes(int $id): array
    {
        return DB::table('complex_assembly_proxies as p')->join('complex_units as u', 'u.id', '=', 'p.complex_unit_id')->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->where('p.assembly_id', $id)->where('p.status', '<>', ComplexAssemblyProxy::RETIRADO)->orderByRaw('p.status = ? desc', [ComplexAssemblyProxy::POR_APROBAR])->orderBy('p.id')
            ->get(['p.*', 't.code', 'u.unit_code'])->map(fn ($p) => [
                'id' => (int) $p->id, 'tower' => $p->code, 'apartment' => $p->unit_code, 'name' => $p->proxy_name, 'document' => $p->proxy_document,
                'status' => $p->status, 'decision_note' => $p->decision_note, 'vota_desde_la_app' => $p->proxy_user_id !== null,
            ])->values()->all();
    }

    private function apartamentos(int $id): Builder
    {
        return DB::table('complex_assembly_units as x')->join('complex_units as u', 'u.id', '=', 'x.complex_unit_id')->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->where('x.assembly_id', $id);
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private static function limpios(array $datos): array
    {
        unset($datos['documentos']);
        $datos['starts_at'] = CarbonImmutable::parse((string) $datos['starts_at'], (string) config('app.timezone'));
        // El lugar de una virtual o el enlace de una presencial solo confunden.
        $datos['place'] = $datos['mode'] === 'virtual' ? null : $datos['place'];
        $datos['link'] = $datos['mode'] === 'presencial' ? null : $datos['link'];

        return $datos;
    }

    /**
     * @param  list<string>  $estados
     * @param  callable(ComplexAssembly): void  $hacer
     */
    private function con(int $complexId, int $id, array $estados, callable $hacer): ?ComplexAssembly
    {
        return DB::transaction(function () use ($complexId, $id, $estados, $hacer) {
            $a = ComplexAssembly::where('complex_id', $complexId)->whereKey($id)->lockForUpdate()->first();
            if ($a === null) {
                return null;
            }
            self::queEste($a, $estados);
            $hacer($a);

            return $a;
        });
    }

    /** @param  list<string>  $estados */
    public static function queEste(ComplexAssembly $a, array $estados): void
    {
        if (! in_array($a->status, $estados, true)) {
            throw new DomainException(match ($a->status) {
                ComplexAssembly::CITADA => 'La asamblea aún no empieza.',
                ComplexAssembly::EN_CURSO => 'La asamblea ya empezó.',
                ComplexAssembly::TERMINADA => 'La asamblea ya terminó.',
                default => 'La asamblea se canceló.',
            });
        }
    }
}
