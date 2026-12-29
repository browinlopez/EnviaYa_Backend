<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Conjunto\InvitacionDeVisita;
use App\Models\Conjunto\RegistroDeVisita;
use App\Services\Conjuntos\InvitacionesDeVisita;
use App\Services\Conjuntos\UnidadDelConjunto;
use App\Support\FechaIso;
use App\Support\Like;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// La tabla, sus cifras y el Excel salen de aquí: con los mismos filtros dan lo mismo.
final class InvitacionesDelConjunto
{
    /** @param  array<string, mixed>  $f */
    public static function filtradas(int $complexId, array $f): Builder
    {
        $hoy = now()->toDateString();
        $dia = ($f['fecha'] ?? 'visita') === 'creada'
            ? "(i.created_at AT TIME ZONE 'America/Bogota')::date" : 'i.visit_date';

        return DB::table('complex_visit_invitations as i')
            ->join('complex_units as u', 'u.id', '=', 'i.complex_unit_id')
            ->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->join('users as q', 'q.id', '=', 'i.user_id')
            ->where('i.complex_id', $complexId)
            ->when($f['desde'] ?? null, fn ($w, $d) => $w->whereRaw("{$dia} >= ?", [$d]))
            ->when($f['hasta'] ?? null, fn ($w, $d) => $w->whereRaw("{$dia} <= ?", [$d]))
            ->when($f['torre'] ?? null, fn ($w, $x) => $w->where('t.code', UnidadDelConjunto::codigoDeTorre((string) $x)))
            ->when($f['apartamento'] ?? null, fn ($w, $x) => $w->where('u.unit_code', UnidadDelConjunto::codigoDeApartamento((string) $x)))
            ->when($f['estado'] ?? null, fn ($w, $e) => match ($e) {
                InvitacionDeVisita::ANULADA => $w->whereNotNull('i.cancelled_at'),
                InvitacionDeVisita::PASADA => $w->whereNull('i.cancelled_at')->where('i.visit_date', '<', $hoy),
                default => $w->whereNull('i.cancelled_at')->where('i.visit_date', '>=', $hoy),
            })
            ->when(trim((string) ($f['busca'] ?? '')), function ($w, $texto) {
                $como = '%'.Like::escape($texto).'%';
                $cedula = RegistroDeVisita::documento($texto);
                $w->where(fn ($o) => $o->whereRaw("q.name ILIKE ? ESCAPE '".Like::ESCAPE."'", [$como])
                    ->orWhereExists(fn ($r) => $r->from('complex_visit_registrations as r')->whereColumn('r.invitation_id', 'i.id')
                        ->where(fn ($p) => $p->whereRaw("r.name ILIKE ? ESCAPE '".Like::ESCAPE."'", [$como])
                            ->when($cedula !== '', fn ($c) => $c->orWhere('r.document', 'like', $cedula.'%')))));
            });
    }

    /** @return array{invitaciones: int, registradas: int, entraron: int, apartamentos: int} */
    public static function cifras(Builder $filtradas): array
    {
        $ids = (clone $filtradas)->select('i.id');
        $registros = DB::table('complex_visit_registrations as r')->whereIn('r.invitation_id', $ids);

        return [
            'invitaciones' => (clone $filtradas)->count(),
            'registradas' => (clone $registros)->count(),
            'entraron' => (clone $registros)->whereExists(fn ($q) => $q->from('complex_entries as x')
                ->whereColumn('x.visit_registration_id', 'r.id'))->count(),
            'apartamentos' => (clone $filtradas)->distinct()->count('i.complex_unit_id'),
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function filas(Builder $consulta): array
    {
        $registros = 'SELECT COUNT(*) FROM complex_visit_registrations r WHERE r.invitation_id = i.id';
        $hoy = now()->toDateString();

        return $consulta->orderByDesc('i.visit_date')->orderByDesc('i.id')
            ->get(['i.id', 'i.title', 'i.visit_date', 'i.created_at', 'i.cancelled_at', 't.code as tower', 'u.unit_code',
                'q.name as resident',
                DB::raw("({$registros}) as registradas"),
                DB::raw("({$registros} AND EXISTS (SELECT 1 FROM complex_entries x WHERE x.visit_registration_id = r.id)) as entraron"),
            ])
            ->map(fn ($i) => [
                'id' => (int) $i->id, 'title' => $i->title, 'tower' => $i->tower, 'apartment' => $i->unit_code,
                'resident' => $i->resident, 'visit_date' => (string) $i->visit_date, 'created_at' => FechaIso::de($i->created_at),
                'status' => match (true) {
                    $i->cancelled_at !== null => InvitacionDeVisita::ANULADA,
                    (string) $i->visit_date < $hoy => InvitacionDeVisita::PASADA,
                    default => InvitacionDeVisita::VIGENTE,
                },
                'registered' => (int) $i->registradas, 'entered' => (int) $i->entraron,
            ])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    public static function personas(InvitacionDeVisita $i): array
    {
        $registros = $i->registros()->orderBy('id')->get();
        $entradas = InvitacionesDeVisita::entradasDe($registros->pluck('id')->toBase());

        return $registros->map(fn (RegistroDeVisita $r) => [
            'id' => $r->id, 'name' => $r->name, 'document' => $r->document, 'phone' => $r->phone,
            'vehicle' => $r->vehicle, 'plate' => $r->plate,
            'status' => InvitacionesDeVisita::estadoDe($entradas[$r->id] ?? null, $i),
            'entered_at' => FechaIso::de($entradas[$r->id]->created_at ?? null),
            'exited_at' => FechaIso::de($entradas[$r->id]->exited_at ?? null),
        ])->values()->all();
    }
}
