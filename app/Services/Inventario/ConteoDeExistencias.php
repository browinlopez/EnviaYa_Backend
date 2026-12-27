<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use App\Models\Product\ProductBusiness;
use App\Support\UnidadDeVenta;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// El conteo, siempre disponible: sirve de primera carga y al aprobarse deja el saldo en lo contado.
final class ConteoDeExistencias
{
    // El conteo es del día de la tienda, en hora de Colombia: a medianoche el borrador vence.
    public const ZONA = 'America/Bogota';

    public function __construct(private readonly InventarioV3 $inventario) {}

    /** @return list<array<string, mixed>> */
    public function lista(int $negocioId): array
    {
        $this->anularVencidos($negocioId);

        return DB::table('inventory_counts as c')->where('c.business_id', $negocioId)->orderByDesc('c.id')->limit(50)
            ->get(['c.id', 'c.status', 'c.created_at', 'c.approved_at', 'c.expired_at',
                DB::raw('(select count(*) from app.inventory_count_items i where i.inventory_count_id = c.id) as productos')])
            ->map(fn ($f) => ['id' => (int) $f->id, 'status' => $f->status, 'created_at' => $f->created_at,
                'approved_at' => $f->approved_at, 'productos' => (int) $f->productos] + self::delDia($f))
            ->values()->all();
    }

    // Borrado suave: el borrador de otro día queda cancelado y con la hora en que venció.
    public function anularVencidos(int $negocioId): int
    {
        return DB::table('inventory_counts')->where('business_id', $negocioId)->where('status', 'draft')
            ->where('created_at', '<', self::inicioDeHoy())
            ->update(['status' => 'cancelled', 'expired_at' => now()]);
    }

    private static function inicioDeHoy(): CarbonImmutable
    {
        return CarbonImmutable::now(self::ZONA)->startOfDay();
    }

    /** @return array{abierto_at: string, vence_hoy: bool, vencio: bool} */
    private static function delDia(object $conteo): array
    {
        return [
            'abierto_at' => CarbonImmutable::parse($conteo->created_at)->toIso8601String(),
            'vence_hoy' => $conteo->status === 'draft' && CarbonImmutable::parse($conteo->created_at)->gte(self::inicioDeHoy()),
            'vencio' => $conteo->expired_at !== null,
        ];
    }

    // Un borrador abierto a la vez: dos conteos en paralelo se pisarían al aprobar.
    public function abrir(int $negocioId, ?int $autor): int
    {
        return DB::transaction(function () use ($negocioId, $autor) {
            DB::table('businesses')->where('id', $negocioId)->lockForUpdate()->value('id');
            $this->anularVencidos($negocioId);
            $abierto = DB::table('inventory_counts')->where('business_id', $negocioId)->where('status', 'draft')->value('id');

            return $abierto !== null ? (int) $abierto : (int) DB::table('inventory_counts')->insertGetId([
                'business_id' => $negocioId, 'status' => 'draft', 'counted_by' => $autor, 'created_at' => now(),
            ]);
        });
    }

    /** @return array<string, mixed> */
    public function ver(int $negocioId, int $id): array
    {
        $this->anularVencidos($negocioId);
        $conteo = DB::table('inventory_counts')->where('business_id', $negocioId)->where('id', $id)->first();
        if ($conteo === null) {
            throw new RuntimeException('no_existe');
        }

        $renglones = DB::table('inventory_count_items as i')->join('business_products as bp', 'bp.id', '=', 'i.business_product_id')
            ->join('products as p', 'p.id', '=', 'bp.product_id')
            ->leftJoin('v_inventory_availability as a', 'a.business_product_id', '=', 'i.business_product_id')
            ->where('i.inventory_count_id', $id)->orderBy('p.name')
            ->get(['i.business_product_id', 'bp.product_id', 'p.name', 'p.barcode', 'bp.display_unit', 'i.expected_quantity', 'i.counted_quantity', 'i.notes', 'a.on_hand'])
            ->map(function ($r) {
                $f = UnidadDeVenta::factor($r->display_unit);
                $esperado = round((float) $r->expected_quantity / $f, 3);
                $contado = round((float) $r->counted_quantity / $f, 3);
                $ahora = round((float) ($r->on_hand ?? 0) / $f, 3);

                return [
                    'products_id' => (int) $r->product_id, 'name' => $r->name, 'barcode' => $r->barcode,
                    'esperado' => $esperado, 'contado' => $contado, 'diferencia' => round($contado - $esperado, 3),
                    // Se vendió o entró algo después de contarlo: el tendero decide si lo vuelve a contar.
                    'cambio_mientras_contaba' => $ahora != $esperado, 'nota' => $r->notes,
                ];
            })->values()->all();

        return ['id' => (int) $conteo->id, 'status' => $conteo->status, 'created_at' => $conteo->created_at,
            'approved_at' => $conteo->approved_at] + self::delDia($conteo) + ['renglones' => $renglones];
    }

    // Lo esperado es lo físico al contar (lo apartado también está en el estante); recontar reemplaza.
    public function anotar(int $negocioId, int $id, int $productoId, float $contado, ?string $nota): void
    {
        $this->borrador($negocioId, $id);
        $oferta = $this->oferta($negocioId, $productoId);
        $enV3 = $this->inventario->enLaV3($oferta, $contado);
        $esperado = (float) ($this->inventario->saldo((int) $oferta->id)['on_hand'] ?? 0);

        DB::table('inventory_count_items')->upsert([[
            'inventory_count_id' => $id, 'business_id' => $negocioId, 'business_product_id' => $oferta->id,
            'expected_quantity' => $esperado, 'counted_quantity' => $enV3, 'notes' => $nota,
        ]], ['inventory_count_id', 'business_product_id'], ['expected_quantity', 'counted_quantity', 'notes']);
    }

    public function quitar(int $negocioId, int $id, int $productoId): void
    {
        $this->borrador($negocioId, $id);
        $oferta = $this->oferta($negocioId, $productoId);
        DB::table('inventory_count_items')->where('inventory_count_id', $id)->where('business_product_id', $oferta->id)->delete();
    }

    public function cancelar(int $negocioId, int $id): void
    {
        $this->borrador($negocioId, $id);
        DB::table('inventory_counts')->where('id', $id)->update(['status' => 'cancelled']);
    }

    // La clave por conteo y producto hace que aprobar dos veces no ajuste dos veces.
    public function aprobar(int $negocioId, int $id, int $autor): int
    {
        $this->anularVencidos($negocioId);

        return DB::transaction(function () use ($negocioId, $id, $autor) {
            $conteo = DB::table('inventory_counts')->where('business_id', $negocioId)->where('id', $id)->lockForUpdate()->first();
            $estado = $conteo?->status;
            if ($estado === 'approved') {
                return 0;
            }
            if ($conteo?->expired_at !== null) {
                throw new ConteoVencido;
            }
            if ($estado !== 'draft' && $estado !== 'submitted') {
                throw new RuntimeException($estado === null ? 'no_existe' : 'cerrado');
            }

            $renglones = DB::table('inventory_count_items')->where('inventory_count_id', $id)->get();
            if ($renglones->isEmpty()) {
                throw new CantidadInvalida('El conteo no tiene productos todavía.');
            }

            $ajustados = 0;
            foreach ($renglones as $r) {
                $oferta = ProductBusiness::findOrFail((int) $r->business_product_id);
                $contado = (float) $r->counted_quantity / $oferta->factorDeLaUnidad();
                if ($this->inventario->ajustarA($oferta, $contado, $autor, "conteo:{$id}", fisico: true) !== null) {
                    $ajustados++;
                }
            }

            DB::table('inventory_counts')->where('id', $id)->update(['status' => 'approved', 'approved_by' => $autor, 'approved_at' => now()]);

            return $ajustados;
        });
    }

    private function borrador(int $negocioId, int $id): void
    {
        $this->anularVencidos($negocioId);
        $conteo = DB::table('inventory_counts')->where('business_id', $negocioId)->where('id', $id)->first(['status', 'expired_at']);
        $estado = $conteo?->status;
        if ($estado === null) {
            throw new RuntimeException('no_existe');
        }
        if ($conteo->expired_at !== null) {
            throw new ConteoVencido;
        }
        if ($estado !== 'draft') {
            throw new RuntimeException('cerrado');
        }
    }

    private function oferta(int $negocioId, int $productoId): ProductBusiness
    {
        $oferta = ProductBusiness::where('business_id', $negocioId)->where('product_id', $productoId)->first();
        if ($oferta === null) {
            throw new CantidadInvalida('Ese producto no está en tu tienda.');
        }

        return $oferta;
    }
}
