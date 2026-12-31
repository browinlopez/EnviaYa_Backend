<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexAssembly;
use App\Models\Conjunto\ComplexAssemblyProxy as Poder;
use App\Models\Conjunto\ComplexAssemblyQuestion as Votacion;
use App\Models\Conjunto\ComplexStaff;
use App\Services\FotosDeCasos;
use DomainException;
use Illuminate\Support\Facades\DB;

// La asamblea desde la app. Participa el dueño revisado en el censo, o su apoderado.
final class AsambleaDelVecino
{
    public function __construct(private readonly VotacionesDeLaAsamblea $votaciones, private readonly FotosDeCasos $archivos) {}

    /** @return array<string, mixed> */
    public function lista(MiResidencia $r, int $quien): array
    {
        return [
            'soy_propietario' => PropietariosDelConjunto::esDueno($r->complexId, $r->unidadId, $quien),
            'data' => ComplexAssembly::where('complex_id', $r->complexId)->orderByDesc('starts_at')->limit(20)->get()->map(fn ($a) => AsambleaDelConjunto::ficha($a))->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    public function una(MiResidencia $r, int $quien, int $id): ?array
    {
        $a = ComplexAssembly::where('complex_id', $r->complexId)->whereKey($id)->first();
        if ($a === null) {
            return null;
        }
        $mios = $this->misApartamentos($r, $quien, $a);
        $ficha = AsambleaDelConjunto::ficha($a) + ['agenda' => $a->agenda, 'cancel_reason' => $a->cancel_reason, 'participo' => $mios !== []];
        // El enlace, los documentos y los resultados son de los dueños y sus apoderados.
        if ($mios === []) {
            return $ficha + ['link' => null, 'documentos' => [], 'acta' => null, 'quorum' => null, 'apartamentos' => [], 'votaciones' => []];
        }
        $unidades = array_column($mios, 'unit_id');
        $votaciones = Votacion::where('assembly_id', $id)->whereIn('status', [Votacion::ABIERTA, Votacion::CERRADA])->orderByDesc('id')->get();
        $votados = DB::table('complex_assembly_votes')->whereIn('question_id', $votaciones->modelKeys())->whereIn('complex_unit_id', $unidades)->get(['question_id', 'complex_unit_id'])->groupBy('question_id');

        return $ficha + [
            'link' => $a->link, 'documentos' => $this->archivos->conTipo(FotosDeCasos::DE_UNA_ASAMBLEA, $id),
            'acta' => $this->archivos->conTipo(FotosDeCasos::ACTA, $id)[0] ?? null, 'quorum' => AsambleaDelConjunto::quorum($a), 'apartamentos' => $mios,
            'votaciones' => $votaciones->map(fn (Votacion $v) => $this->votaciones->ficha($v) + [
                'ya_votaron' => array_values(($votados[$v->id] ?? collect())->pluck('complex_unit_id')->map(fn ($u) => (int) $u)->all()),
            ])->all(),
        ];
    }

    public function diceSiVa(MiResidencia $r, int $quien, int $id, int $unidad, bool $va): ?bool
    {
        return $this->con($r, $quien, $id, $unidad, [ComplexAssembly::CITADA], fn () => DB::table('complex_assembly_units')->upsert(
            ['assembly_id' => $id, 'complex_unit_id' => $unidad, 'will_attend' => $va, 'created_at' => now(), 'updated_at' => now()],
            ['assembly_id', 'complex_unit_id'], ['will_attend', 'updated_at'],
        ));
    }

    public function llego(MiResidencia $r, int $quien, int $id, int $unidad): ?bool
    {
        return $this->con($r, $quien, $id, $unidad, [ComplexAssembly::EN_CURSO], function () use ($quien, $id, $unidad) {
            if (! DB::table('complex_assembly_units')->where('assembly_id', $id)->where('complex_unit_id', $unidad)->whereNotNull('coefficient')->exists()) {
                throw new DomainException('Tu apartamento no tiene coeficiente cargado. Habla con la administración.');
            }
            AsambleaDelConjunto::marcar($id, $unidad, true, (string) DB::table('users')->where('id', $quien)->value('name'));
        });
    }

    public function vota(MiResidencia $r, int $quien, int $id, int $votacion, int $unidad, int $opcion): ?bool
    {
        $a = ComplexAssembly::where('complex_id', $r->complexId)->whereKey($id)->first();
        if ($a === null) {
            return null;
        }
        AsambleaDelConjunto::queEste($a, [ComplexAssembly::EN_CURSO]);
        $this->queSeaMio($r, $quien, $a, $unidad);

        return $this->votaciones->votar($id, $votacion, $unidad, $opcion, $quien);
    }

    /** @param  array{name: string, document: string, email?: string|null}  $datos */
    public function daPoder(MiResidencia $r, int $quien, int $id, array $datos): ?bool
    {
        return $this->conElDueno($r, $quien, $id, function (ComplexAssembly $a) use ($r, $quien, $datos) {
            if ($this->suPoder($a->id, $r->unidadId) !== null) {
                throw new DomainException('Ya diste un poder para esta asamblea. Retíralo si quieres dar otro.');
            }
            $poder = Poder::create([
                'assembly_id' => $a->id, 'complex_unit_id' => $r->unidadId, 'granted_by' => $quien, 'proxy_name' => trim($datos['name']),
                'proxy_document' => (string) preg_replace('/\D/', '', $datos['document']), 'proxy_user_id' => $this->suCuenta($r->complexId, $quien, $datos['email'] ?? null),
                'status' => Poder::POR_APROBAR,
            ]);
            AvisarAlConjunto::dispatch(ComplexStaff::administradoresDe($a->complex_id), 'poder_por_aprobar', "El apartamento {$r->apartamento} de la torre {$r->torre} dio un poder.",
                ['complex_id' => $a->complex_id, 'assembly_id' => $a->id, 'proxy_id' => (int) $poder->getKey()])->afterCommit();
        });
    }

    public function retiraPoder(MiResidencia $r, int $quien, int $id): ?bool
    {
        return $this->conElDueno($r, $quien, $id, function (ComplexAssembly $a) use ($r) {
            $p = $this->suPoder($a->id, $r->unidadId);
            if ($p === null) {
                throw new DomainException('No tienes un poder vigente.');
            }
            $p->update(['status' => Poder::RETIRADO]);
        });
    }

    /** @return list<array<string, mixed>> */
    private function misApartamentos(MiResidencia $r, int $quien, ComplexAssembly $a): array
    {
        $deOtros = Poder::where('assembly_id', $a->id)->where('status', Poder::APROBADO)->where('proxy_user_id', $quien)->pluck('complex_unit_id')->map(fn ($u) => (int) $u)->all();
        $ids = array_unique([...(PropietariosDelConjunto::esDueno($r->complexId, $r->unidadId, $quien) ? [$r->unidadId] : []), ...$deOtros]);
        if ($ids === []) {
            return [];
        }

        return array_values(DB::table('complex_units as u')->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->leftJoin('complex_assembly_units as x', fn ($j) => $j->on('x.complex_unit_id', '=', 'u.id')->where('x.assembly_id', $a->id))
            ->whereIn('u.id', $ids)->orderByRaw('u.id = ? desc', [$r->unidadId])->orderBy('u.id')
            ->get(['u.id', 't.code', 'u.unit_code', 'x.coefficient', 'x.may_vote', 'x.will_attend', 'x.present_at', 'x.left_at'])
            ->map(function ($x) use ($deOtros, $a) {
                $esPoder = in_array((int) $x->id, $deOtros, true);
                $dado = $esPoder ? null : $this->suPoder($a->id, (int) $x->id, true);

                return [
                    'unit_id' => (int) $x->id, 'tower' => $x->code, 'apartment' => $x->unit_code, 'coefficient' => $x->coefficient === null ? null : (float) $x->coefficient,
                    'por_poder' => $esPoder, 'will_attend' => $x->will_attend, 'present' => $x->present_at !== null && $x->left_at === null, 'may_vote' => (bool) ($x->may_vote ?? true),
                    'poder' => $dado === null ? null : ['name' => $dado->proxy_name, 'status' => $dado->status, 'decision_note' => $dado->decision_note],
                ];
            })->all());
    }

    private function suPoder(int $asamblea, int $unidad, bool $conRechazado = false): ?Poder
    {
        return Poder::where('assembly_id', $asamblea)->where('complex_unit_id', $unidad)
            ->whereIn('status', $conRechazado ? [...Poder::VIGENTES, Poder::RECHAZADO] : Poder::VIGENTES)->orderByDesc('id')->first();
    }

    // Solo quien vive aquí confirmado puede votar desde su app. No se le dice al dueño si la encontró.
    private function suCuenta(int $complexId, int $quien, ?string $correo): ?int
    {
        if ($correo === null || trim($correo) === '') {
            return null;
        }
        $id = DB::table('users')->whereRaw('lower(email) = ?', [mb_strtolower(trim($correo))])->where('id', '<>', $quien)->value('id');
        $vive = $id === null ? null : MiResidencia::de((int) $id);

        return $vive?->confirmada() && $vive->complexId === $complexId ? (int) $id : null;
    }

    private function queSeaMio(MiResidencia $r, int $quien, ComplexAssembly $a, int $unidad): void
    {
        if (! in_array($unidad, array_column($this->misApartamentos($r, $quien, $a), 'unit_id'), true)) {
            throw new DomainException('Solo participa el propietario que la administración ya revisó, o su apoderado.');
        }
    }

    /** @param  callable(ComplexAssembly): void  $hacer */
    private function conElDueno(MiResidencia $r, int $quien, int $id, callable $hacer): ?bool
    {
        return $this->bloqueada($r, $id, [ComplexAssembly::CITADA, ComplexAssembly::EN_CURSO], function (ComplexAssembly $a) use ($r, $quien, $hacer) {
            if (! PropietariosDelConjunto::esDueno($r->complexId, $r->unidadId, $quien)) {
                throw new DomainException('Solo el propietario que la administración ya revisó puede dar un poder.');
            }
            $hacer($a);
        });
    }

    /**
     * @param  list<string>  $estados
     * @param  callable(): mixed  $hacer
     */
    private function con(MiResidencia $r, int $quien, int $id, int $unidad, array $estados, callable $hacer): ?bool
    {
        return $this->bloqueada($r, $id, $estados, function (ComplexAssembly $a) use ($r, $quien, $unidad, $hacer) {
            $this->queSeaMio($r, $quien, $a, $unidad);
            $hacer();
        });
    }

    /**
     * @param  list<string>  $estados
     * @param  callable(ComplexAssembly): void  $hacer
     */
    private function bloqueada(MiResidencia $r, int $id, array $estados, callable $hacer): ?bool
    {
        return DB::transaction(function () use ($r, $id, $estados, $hacer) {
            $a = ComplexAssembly::where('complex_id', $r->complexId)->whereKey($id)->lockForUpdate()->first();
            if ($a === null) {
                return null;
            }
            AsambleaDelConjunto::queEste($a, $estados);
            $hacer($a);

            return true;
        });
    }
}
