<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexPackage;
use App\Support\ExtensionSegura;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

// El celador anota lo que llega y a quién se lo entregó; al apartamento le avisa la app.
final class PaquetesDeLaPorteria
{
    public const TOPE_DE_LISTA = 200;

    public const ENTIDAD = 'complex_package';

    // La foto es del paquete, no de la persona: pasados 90 días se borra (paquetes:podar-fotos).
    public const DIAS_DE_FOTO = 90;

    private const DISCO = 'r2';

    public function __construct(private readonly UnidadDelConjunto $unidades) {}

    // Con unidad es lo que ve el vecino: desde que vive ahí, no lo de quien vivía antes.
    /** @return list<array<string, mixed>> */
    public function lista(int $complexId, ?string $estado, ?string $busca, ?int $unidad = null, ?CarbonInterface $desde = null): array
    {
        $filas = DB::table('complex_packages as p')
            ->join('complex_units as u', 'u.id', '=', 'p.complex_unit_id')
            ->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->where('p.complex_id', $complexId)
            ->when($unidad, fn ($q) => $q->where('p.complex_unit_id', $unidad))
            ->when($desde, fn ($q) => $q->where('p.received_at', '>=', $desde))
            ->when($estado, fn ($q) => $q->where('p.status', $estado))
            ->when($busca, function ($q) use ($busca) {
                $texto = '%'.Str::lower((string) $busca).'%';
                $q->where(fn ($w) => $w->whereRaw("lower(t.code || ' ' || u.unit_code) like ?", [$texto])
                    ->orWhereRaw('lower(coalesce(p.carrier, \'\')) like ?', [$texto])
                    ->orWhereRaw('lower(coalesce(p.description, \'\')) like ?', [$texto]));
            })
            ->orderByRaw("p.status = 'en_porteria' desc")->orderByDesc('p.received_at')
            ->limit(self::TOPE_DE_LISTA)
            ->get(['p.*', 't.code as tower_code', 'u.unit_code']);

        $fotos = DB::table('media_files')->where('entity_type', self::ENTIDAD)->whereIn('entity_id', $filas->pluck('id'))
            ->pluck('object_key', 'entity_id');

        return $filas->map(fn ($p) => [
            'id' => (int) $p->id, 'tower' => $p->tower_code, 'apartment' => $p->unit_code,
            'carrier' => $p->carrier, 'description' => $p->description, 'status' => $p->status,
            'notified_count' => (int) $p->notified_count, 'received_at' => self::iso($p->received_at),
            'delivered_to' => $p->delivered_to, 'delivered_at' => self::iso($p->delivered_at),
            'photo_url' => isset($fotos[$p->id]) ? $this->url((string) $fotos[$p->id]) : null,
        ])->values()->all();
    }

    public function cuantosEsperan(int $complexId, int $unidad, CarbonInterface $desde): int
    {
        return ComplexPackage::where('complex_id', $complexId)->where('complex_unit_id', $unidad)
            ->where('status', ComplexPackage::EN_PORTERIA)->where('received_at', '>=', $desde)->count();
    }

    /** @param array<string, mixed> $datos */
    public function registrar(int $complexId, int $porQuien, array $datos, ?UploadedFile $foto): ComplexPackage
    {
        $unidad = $this->unidades->buscarOCrear($complexId, $datos['tower'] ?? null, $datos['apartment'] ?? null);
        if ($unidad === null) {
            throw new RuntimeException('Escribe la torre y el apartamento del paquete.');
        }
        if ($foto !== null && ! $this->hayAlmacen()) {
            throw new RuntimeException('Este servidor aún no guarda fotos: registra el paquete sin foto.');
        }

        $vecinos = VecinosDelConjunto::deLaUnidad($complexId, $unidad);
        $paquete = DB::transaction(function () use ($complexId, $porQuien, $datos, $unidad, $vecinos, $foto) {
            $paquete = ComplexPackage::create([
                'complex_id' => $complexId, 'complex_unit_id' => $unidad,
                'carrier' => self::limpio($datos['carrier'] ?? null), 'description' => self::limpio($datos['description'] ?? null),
                'status' => ComplexPackage::EN_PORTERIA, 'notified_count' => count($vecinos),
                'received_by' => $porQuien, 'received_at' => now(),
            ]);
            if ($foto !== null) {
                $this->guardarFoto($paquete, $foto, $porQuien);
            }

            return $paquete;
        });

        if ($vecinos !== []) {
            $de = $paquete->carrier ? " de {$paquete->carrier}" : '';
            AvisarAlConjunto::dispatch($vecinos, 'paquete_en_porteria', "Te espera un paquete{$de} en la portería.", [
                'complex_id' => $complexId, 'package_id' => (int) $paquete->id,
            ])->afterCommit();
        }

        return $paquete;
    }

    public function cerrar(int $complexId, int $id, int $porQuien, string $estado, ?string $aQuien): ?ComplexPackage
    {
        return DB::transaction(function () use ($complexId, $id, $porQuien, $estado, $aQuien) {
            $paquete = ComplexPackage::where('complex_id', $complexId)->whereKey($id)->lockForUpdate()->first();
            if (! $paquete) {
                return null;
            }
            if ($paquete->status !== ComplexPackage::EN_PORTERIA) {
                throw new RuntimeException('Ese paquete ya salió de la portería.');
            }

            $paquete->update([
                'status' => $estado, 'delivered_by' => $porQuien, 'delivered_at' => now(),
                'delivered_to' => self::limpio($aQuien),
            ]);

            $vecinos = VecinosDelConjunto::deLaUnidad($complexId, (int) $paquete->complex_unit_id);
            if ($estado === ComplexPackage::ENTREGADO && $vecinos !== []) {
                AvisarAlConjunto::dispatch($vecinos, 'paquete_entregado', "Tu paquete se lo llevó {$paquete->delivered_to}.", [
                    'complex_id' => $complexId, 'package_id' => (int) $paquete->id,
                ])->afterCommit();
            }

            return $paquete;
        });
    }

    // Lo llama el comando diario: la foto deja de hacer falta cuando el paquete ya es historia.
    public function podarFotos(): int
    {
        $viejas = DB::table('media_files as m')->join('complex_packages as p', 'p.id', '=', 'm.entity_id')
            ->where('m.entity_type', self::ENTIDAD)->where('p.received_at', '<', now()->subDays(self::DIAS_DE_FOTO))
            ->get(['m.id', 'm.object_key']);

        foreach ($viejas as $foto) {
            if ($this->hayAlmacen()) {
                Storage::disk(self::DISCO)->delete($foto->object_key);
            }
            DB::table('media_files')->where('id', $foto->id)->delete();
        }

        return $viejas->count();
    }

    private function guardarFoto(ComplexPackage $paquete, UploadedFile $foto, int $porQuien): void
    {
        $ruta = 'paquetes/'.now()->format('Y-m').'/paquete-'.$paquete->id.'-'.Str::lower(Str::random(8))
            .'.'.ExtensionSegura::de($foto, 'jpg');
        Storage::disk(self::DISCO)->put($ruta, (string) file_get_contents($foto->getRealPath()), ['ContentType' => $foto->getMimeType()]);

        DB::table('media_files')->insert([
            'entity_type' => self::ENTIDAD, 'entity_id' => $paquete->id, 'type' => 'foto', 'object_key' => $ruta,
            'original_name' => $foto->getClientOriginalName(), 'mime_type' => $foto->getMimeType(),
            'size_bytes' => $foto->getSize(), 'is_primary' => true, 'uploaded_by' => $porQuien,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function hayAlmacen(): bool
    {
        return (bool) config('filesystems.disks.'.self::DISCO.'.key');
    }

    private function url(string $key): ?string
    {
        return $this->hayAlmacen() ? Storage::disk(self::DISCO)->temporaryUrl($key, now()->addHour()) : null;
    }

    private static function limpio(mixed $texto): ?string
    {
        $t = trim((string) $texto);

        return $t === '' ? null : $t;
    }

    private static function iso(?string $fecha): ?string
    {
        return $fecha === null ? null : Carbon::parse($fecha)->toIso8601String();
    }
}
