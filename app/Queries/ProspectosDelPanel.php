<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Area;
use App\Models\Comercial\Prospect;
use App\Models\Marketing\Promoter;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Las cifras siguen a lo captado en el periodo: de esos, cuántos se registraron y compraron.
class ProspectosDelPanel
{
    private const ZONA = 'America/Bogota';

    // El tablero es la llave de gerencia: sin él solo se ve lo asignado o lo captado por uno mismo.
    public static function veTodos(User $usuario): bool
    {
        return (bool) $usuario->area?->puedeVer('comercial', $usuario->access_level ?? Area::NIVEL_GESTOR);
    }

    public function visiblesPara(User $usuario): Builder
    {
        $id = (int) $usuario->getKey();

        return $this->filas()->when(! self::veTodos($usuario), fn (Builder $q) => $q->where(
            fn (Builder $w) => $w->where('p.assigned_to', $id)->orWhere('p.captured_by', $id)
        ));
    }

    public function filas(): Builder
    {
        return DB::table('prospects as p')
            ->leftJoin('residential_complexes as c', 'c.id', '=', 'p.complex_id')
            ->leftJoin('promoters as i', 'i.id', '=', 'p.promoter_id')
            ->leftJoin('users as cap', 'cap.id', '=', 'p.captured_by')
            ->leftJoin('users as ase', 'ase.id', '=', 'p.assigned_to')
            ->leftJoin('businesses as nb', 'nb.id', '=', 'p.converted_business_id')
            ->select([
                'p.id', 'p.kind', 'p.source', 'p.stage', 'p.name', 'p.phone', 'p.email', 'p.complex_id',
                'c.name as complex_name', 'p.tower_unit', 'p.business_name', 'p.neighborhood', 'p.notes',
                'p.latitude', 'p.longitude', 'p.promoter_id', 'i.name as promoter_name', 'i.code as promoter_code',
                'p.captured_by', 'cap.name as captured_by_name', 'p.assigned_to', 'ase.name as assigned_to_name',
                'p.captured_at', 'p.registered_at', 'p.first_purchase_at', 'p.converted_user_id', 'p.landing_request_id',
                'p.next_contact_at', 'p.next_contact_note', 'p.converted_business_id', 'nb.name as converted_business_name',
            ])
            ->selectRaw('round((extract(epoch from (p.registered_at - p.captured_at)) / 86400)::numeric, 1)::float as dias_a_registro');
    }

    // Vencidos y de hoy, en días de Colombia: lo que el asesor tiene que mover antes de irse.
    public static function paraHoy(Builder $q): Builder
    {
        return $q->where('p.next_contact_at', '<=', Carbon::now(self::ZONA)->toDateString());
    }

    public function fila(int $id): ?object
    {
        return $this->filas()->where('p.id', $id)->first();
    }

    // Si ya lo había captado otra persona, no se le muestran los datos que anotó ella.
    /** @param array<string, mixed> $datos @return object|array<string, mixed>|null */
    public function paraQuienCapta(Prospect $p, array $datos, User $usuario): object|array|null
    {
        return $this->visiblesPara($usuario)->where('p.id', $p->id)->first()
            ?? ['id' => $p->id, 'kind' => $p->kind, 'stage' => $p->stage, 'name' => $datos['name'], 'phone' => $p->phone];
    }

    /** @return Collection<int, \stdClass> */
    public function eventos(int $prospectoId): Collection
    {
        return DB::table('prospect_events as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->where('e.prospect_id', $prospectoId)
            ->orderByDesc('e.id')
            ->limit(200)
            ->get(['e.id', 'e.type', 'e.from_stage', 'e.to_stage', 'e.note', 'u.name as user_name', 'e.created_at']);
    }

    /** @return array<string, mixed> */
    public function resumen(CarbonInterface $desde, CarbonInterface $hasta): array
    {
        $porDia = $this->captados($desde, $hasta)
            ->selectRaw("(p.captured_at at time zone '".self::ZONA."')::date::text as fecha, count(*) as captados, count(p.registered_at) as registrados")
            ->groupBy('fecha')->get()->keyBy('fecha');

        $serie = [];
        for ($dia = $desde->copy()->startOfDay(); $dia->lte($hasta); $dia->addDay()) {
            $f = $dia->toDateString();
            $serie[] = ['fecha' => $f, 'captados' => (int) ($porDia[$f]->captados ?? 0), 'registrados' => (int) ($porDia[$f]->registrados ?? 0)];
        }

        $etapas = $this->captados($desde, $hasta)->groupBy('p.stage')->selectRaw('p.stage, count(*) as total')->pluck('total', 'stage');

        return [
            'periodo' => ['desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString()],
            'cifras' => $this->cifras($desde, $hasta),
            'serie' => $serie,
            'embudo' => array_map(fn (string $e) => ['etapa' => $e, 'total' => (int) ($etapas[$e] ?? 0)], Prospect::ETAPAS),
            'impulsadores' => $this->porImpulsador($desde, $hasta),
            'conjuntos' => $this->porConjunto($desde, $hasta),
            'fuentes' => $this->captados($desde, $hasta)->groupBy('p.source')->orderByDesc('captados')
                ->selectRaw('p.source as fuente, count(*) as captados, count(p.registered_at) as registrados')->get(),
            'pendientes' => [
                'negocios_por_aprobar' => DB::table('businesses')->where('approval_status', 'pendiente')->count(),
                'solicitudes_nuevas' => DB::table('landing_requests')->where('status', 0)
                    ->whereIn('type', ['business', 'residential_complex', 'neighbor'])->count(),
            ],
        ];
    }

    /** @return array<string, mixed> lo mismo del tablero, para el reporte comercial */
    public function paraElReporte(CarbonInterface $desde, CarbonInterface $hasta): array
    {
        return [
            'cifras' => $this->cifras($desde, $hasta),
            'impulsadores' => $this->porImpulsador($desde, $hasta),
            'conjuntos' => $this->porConjunto($desde, $hasta),
        ];
    }

    /** @return array<string, mixed> solo lo que captó esta persona */
    public function mias(User $usuario): array
    {
        $id = (int) $usuario->getKey();
        $impulsador = Promoter::where('user_id', $id)->first(['id', 'name', 'code', 'monthly_goal']);
        $hoy = Carbon::now(self::ZONA)->startOfDay();
        $mes = $hoy->copy()->startOfMonth();
        $propias = fn () => DB::table('prospects')->where('captured_by', $id);

        return [
            'impulsador' => $impulsador ? ['id' => $impulsador->id, 'nombre' => $impulsador->name, 'codigo' => $impulsador->code, 'meta' => $impulsador->meta()] : null,
            'cifras' => [
                'hoy' => $propias()->where('captured_at', '>=', $hoy)->count(),
                'mes' => $propias()->where('captured_at', '>=', $mes)->count(),
                'registrados_mes' => $propias()->where('registered_at', '>=', $mes)->count(),
                'atribuidos_mes' => $impulsador ? DB::table('promoter_downloads')
                    ->where('promoter_id', $impulsador->id)->where('created_at', '>=', $mes)->count() : 0,
                'comision_mes' => $impulsador ? (int) DB::table('promoter_downloads')
                    ->where('promoter_id', $impulsador->id)->where('created_at', '>=', $mes)->sum('amount') : 0,
            ],
            'captaciones' => $this->filas()->where('p.captured_by', $id)->orderByDesc('p.captured_at')->limit(100)->get(),
        ];
    }

    /** @return array<string, mixed> */
    private function cifras(CarbonInterface $desde, CarbonInterface $hasta): array
    {
        $c = $this->captados($desde, $hasta)->selectRaw(
            'count(*) as captados, count(p.registered_at) as registrados, count(p.first_purchase_at) as compras,
             avg(extract(epoch from (p.registered_at - p.captured_at)) / 86400) as dias'
        )->first();

        return [
            'captados' => (int) $c->captados,
            'registrados' => (int) $c->registrados,
            'conversion' => self::porcentaje((int) $c->registrados, (int) $c->captados),
            'dias_a_registro' => $c->dias === null ? null : round((float) $c->dias, 1),
            'primeras_compras' => (int) $c->compras,
            'comision' => (int) DB::table('promoter_downloads')->whereBetween('created_at', [$desde, $hasta])->sum('amount'),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function porImpulsador(CarbonInterface $desde, CarbonInterface $hasta): array
    {
        return $this->captados($desde, $hasta)
            ->join('promoters as i', 'i.id', '=', 'p.promoter_id')
            ->groupBy('i.id', 'i.name', 'i.code')
            ->selectRaw('i.id, i.name, i.code, count(*) as captados, count(p.registered_at) as registrados')
            ->orderByDesc('registrados')->orderByDesc('captados')->limit(10)->get()
            ->map(fn ($f) => [
                'promoter_id' => $f->id, 'nombre' => $f->name, 'codigo' => $f->code,
                'captados' => (int) $f->captados, 'registrados' => (int) $f->registrados,
                'conversion' => self::porcentaje((int) $f->registrados, (int) $f->captados),
            ])->values()->all();
    }

    /** @return Collection<int, \stdClass> */
    private function porConjunto(CarbonInterface $desde, CarbonInterface $hasta): Collection
    {
        return $this->captados($desde, $hasta)
            ->join('residential_complexes as c', 'c.id', '=', 'p.complex_id')
            ->groupBy('c.id', 'c.name')
            ->selectRaw('c.id as complex_id, c.name as nombre, count(*) as captados, count(p.registered_at) as registrados')
            ->orderByDesc('captados')->limit(10)->get();
    }

    private function captados(CarbonInterface $desde, CarbonInterface $hasta): Builder
    {
        return DB::table('prospects as p')->whereBetween('p.captured_at', [$desde, $hasta]);
    }

    public static function porcentaje(int $parte, int $total): float
    {
        return $total > 0 ? round($parte * 100 / $total, 1) : 0.0;
    }
}
