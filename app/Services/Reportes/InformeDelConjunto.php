<?php

declare(strict_types=1);

namespace App\Services\Reportes;

use App\Models\Conjunto\ComplexAreaBooking;
use App\Models\Conjunto\ComplexCase;
use App\Models\Conjunto\ComplexMove;
use App\Models\Conjunto\ComplexPackage;
use App\Services\Conjuntos\CensoDelConjunto;
use App\Services\Conjuntos\ModulosDelConjunto;
use App\Services\PulsoDelConjunto;
use App\Support\PdfDeMarca;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// Se muestra en la asamblea: solo cifras, ni un nombre, apartamento o placa.
final class InformeDelConjunto
{
    private const TIPOS_DE_CASO = ['peticion' => 'Peticiones', 'queja' => 'Quejas', 'reclamo' => 'Reclamos', 'sugerencia' => 'Sugerencias'];

    public function __construct(
        private readonly PulsoDelConjunto $pulso,
        private readonly ModulosDelConjunto $modulos,
        private readonly CensoDelConjunto $censo,
    ) {}

    /** @return array<string, mixed> */
    public function datos(int $complexId, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $libro = $this->pulso->reporte($complexId, $desde, $hasta)['libro'];
        $prendidos = $this->modulos->prendidos($complexId);
        $si = fn (string $modulo, callable $cifras) => in_array($modulo, $prendidos, true) ? $cifras() : null;

        return [
            'conjunto' => (string) DB::table('residential_complexes')->where('id', $complexId)->value('name'),
            'desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString(), 'generado' => now()->toIso8601String(),
            'porteria' => [
                'entradas' => $libro['entradas'], 'entradas_anterior' => $libro['entradas_anterior'],
                'pedidos' => $libro['pedidos_recibidos'], 'identificacion' => $libro['identificacion'],
                'por_torre' => collect($libro['por_torre'])->sortBy('torre', SORT_NATURAL)->values()->all(),
                'por_dia' => $libro['por_dia'], 'clases' => $this->clases($complexId, $desde, $hasta),
            ],
            'paquetes' => $si(ModulosDelConjunto::PAQUETES, fn () => $this->porEstado('complex_packages', 'received_at', $complexId, $desde, $hasta)),
            'zonas' => $si(ModulosDelConjunto::ZONAS, fn () => $this->zonas($complexId, $desde, $hasta)),
            'mudanzas' => $si(ModulosDelConjunto::MUDANZAS, fn () => $this->mudanzas($complexId, $desde, $hasta)),
            'pqrs' => $si(ModulosDelConjunto::PQRS, fn () => $this->casos($complexId, $desde, $hasta)),
            'censo' => $si(ModulosDelConjunto::CENSO, fn () => $this->censo->totales($complexId)),
        ];
    }

    /** @param  array<string, mixed>  $datos */
    public function pdf(array $datos): string
    {
        return PdfDeMarca::generar(
            fn (array $paginas) => view('documentos.informe-del-conjunto', ['d' => $datos])->render(),
            pie: "VeciPa'Ya · Informe de {$datos['conjunto']} · ".self::periodo($datos),
            conPortada: true,
        );
    }

    /** @param  array<string, mixed>  $datos */
    public static function periodo(array $datos): string
    {
        $dia = fn (string $f) => CarbonImmutable::parse($f)->locale('es')->isoFormat('D [de] MMMM [de] YYYY');

        return $datos['desde'] === $datos['hasta'] ? $dia($datos['desde']) : 'del '.$dia($datos['desde']).' al '.$dia($datos['hasta']);
    }

    /** @return array<string, int> */
    private function clases(int $complexId, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $n = $this->entre(DB::table('complex_entries')->where('complex_id', $complexId), 'created_at', $desde, $hasta)
            ->groupBy('kind')->selectRaw('kind, count(*) as n')->pluck('n', 'kind');

        return [
            "Domiciliarios de VeciPa'Ya" => (int) ($n['courier'] ?? 0), 'Domicilios de otras aplicaciones' => (int) ($n['external_delivery'] ?? 0),
            'Visitas' => (int) ($n['visitor'] ?? 0), 'Personal de servicio' => (int) ($n['service'] ?? 0),
        ];
    }

    /** @return array<string, int> */
    private function porEstado(string $tabla, string $columna, int $complexId, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        return $this->entre(DB::table($tabla)->where('complex_id', $complexId), $columna, $desde, $hasta)
            ->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status')->map(fn ($n) => (int) $n)
            ->all() + [ComplexPackage::EN_PORTERIA => 0, ComplexPackage::ENTREGADO => 0, ComplexPackage::DEVUELTO => 0];
    }

    /** @return list<array{zona: string, confirmadas: int, canceladas: int, rechazadas: int}> */
    private function zonas(int $complexId, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        return array_values($this->entre(DB::table('complex_area_bookings as r')->join('complex_areas as a', 'a.id', '=', 'r.complex_area_id')
            ->where('r.complex_id', $complexId), 'r.starts_at', $desde, $hasta)
            ->groupBy('a.name')->orderBy('a.name')->selectRaw('a.name')
            ->selectRaw('count(*) filter (where r.status = ?) as si', [ComplexAreaBooking::CONFIRMADA])
            ->selectRaw('count(*) filter (where r.status = ?) as canceladas', [ComplexAreaBooking::CANCELADA])
            ->selectRaw('count(*) filter (where r.status = ?) as rechazadas', [ComplexAreaBooking::RECHAZADA])->get()
            ->map(fn ($z) => [
                'zona' => (string) $z->name, 'confirmadas' => (int) $z->si, 'canceladas' => (int) $z->canceladas, 'rechazadas' => (int) $z->rechazadas,
            ])->all());
    }

    /** @return array{entradas: int, salidas: int} */
    private function mudanzas(int $complexId, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $n = $this->entre(DB::table('complex_moves')->where('complex_id', $complexId)->where('status', ComplexMove::CONFIRMADA), 'starts_at', $desde, $hasta)
            ->groupBy('direction')->selectRaw('direction, count(*) as n')->pluck('n', 'direction');

        return ['entradas' => (int) ($n[ComplexMove::ENTRADA] ?? 0), 'salidas' => (int) ($n[ComplexMove::SALIDA] ?? 0)];
    }

    /** @return array{total: int, terminadas: int, horas: float|null, tipos: list<array{tipo: string, recibidas: int, terminadas: int}>} */
    private function casos(int $complexId, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $filas = $this->entre(DB::table('complex_cases')->where('complex_id', $complexId), 'created_at', $desde, $hasta)
            ->get(['type', 'status', 'created_at', 'answered_at']);
        $listas = $filas->whereIn('status', [ComplexCase::RESUELTO, ComplexCase::CERRADO]);
        $horas = $filas->whereNotNull('answered_at')
            ->map(fn ($c) => CarbonImmutable::parse($c->created_at)->diffInMinutes(CarbonImmutable::parse($c->answered_at)) / 60);

        return [
            'total' => $filas->count(), 'terminadas' => $listas->count(), 'horas' => $horas->isEmpty() ? null : round((float) $horas->avg(), 1),
            'tipos' => array_map(fn (string $t) => [
                'tipo' => self::TIPOS_DE_CASO[$t], 'recibidas' => $filas->where('type', $t)->count(), 'terminadas' => $listas->where('type', $t)->count(),
            ], ComplexCase::TIPOS),
        ];
    }

    private function entre(Builder $q, string $columna, CarbonImmutable $desde, CarbonImmutable $hasta): Builder
    {
        return $q->where($columna, '>=', $desde->startOfDay())->where($columna, '<', $hasta->addDay()->startOfDay());
    }
}
