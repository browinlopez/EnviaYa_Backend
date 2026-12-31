<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operacion\Pqrs;
use App\Support\ExtensionSegura;
use App\Support\FotoLiviana;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

// Fotos de una PQRS: privadas, con enlaces de una hora; se borran 90 días después de cerrada.
final class FotosDeCasos
{
    public const DEL_CONJUNTO = 'complex_case';

    public const DE_LA_APP = 'support_request';

    public const DE_CONVIVENCIA = 'complex_incident';

    // El comprobante de un pago al conjunto: foto o PDF.
    public const DE_UN_PAGO = 'complex_payment';

    // El soporte de un gasto. Dura un año: el contador lo pide al cerrar el año.
    public const DE_UN_GASTO = 'complex_ledger_entry';

    // Lo que se lee antes de la asamblea. Dura un año después de la reunión.
    public const DE_UNA_ASAMBLEA = 'complex_assembly';

    // El acta firmada no se borra: el conjunto tiene que conservarla.
    public const ACTA = 'complex_assembly_minutes';

    // Los que se guardan livianos: solo hay que poder leerlos.
    private const COMPROBANTES = [self::DE_UN_PAGO, self::DE_UN_GASTO];

    // Las que sube el vecino y se van con su cuenta; las de convivencia son evidencia del conjunto.
    public const ENTIDADES = [self::DEL_CONJUNTO, self::DE_LA_APP];

    public const TOPE = 3;

    public const DIAS = 90;

    private const DISCO = 'r2';

    /** @param  list<UploadedFile>  $fotos */
    public function guardar(string $entidad, int $id, array $fotos, int $porQuien): void
    {
        if ($fotos === []) {
            return;
        }
        if (! $this->hayAlmacen()) {
            throw new DomainException(self::puedeIrSinArchivo($entidad) ? 'Ahora no podemos guardar fotos. Envíalo sin fotos.' : 'Ahora no podemos guardar archivos. Inténtalo más tarde.');
        }

        foreach ($fotos as $i => $foto) {
            $liviana = in_array($entidad, self::COMPROBANTES, true) ? FotoLiviana::de($foto) : null;
            $tipo = $liviana === null ? $foto->getMimeType() : 'image/jpeg';
            $ruta = "casos/{$entidad}/".now()->format('Y-m')."/{$id}-".Str::lower(Str::random(16)).'.'.($liviana === null ? ExtensionSegura::de($foto, 'jpg') : 'jpg');
            $quedo = Storage::disk(self::DISCO)->put($ruta, $liviana ?? (string) file_get_contents($foto->getRealPath()), ['ContentType' => $tipo]);
            if (! $quedo) {
                throw new DomainException(self::puedeIrSinArchivo($entidad) ? 'No pudimos guardar las fotos. Inténtalo otra vez o envíalo sin fotos.' : 'No pudimos guardar el archivo. Inténtalo otra vez.');
            }
            DB::table('media_files')->insert([
                'entity_type' => $entidad, 'entity_id' => $id, 'type' => 'foto', 'object_key' => $ruta,
                'original_name' => Str::limit($foto->getClientOriginalName(), 150, ''), 'mime_type' => $tipo,
                'size_bytes' => $liviana === null ? $foto->getSize() : strlen($liviana), 'is_primary' => $i === 0, 'uploaded_by' => $porQuien,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    // En un pago, un gasto o un acta el archivo es lo que importa: no se propone enviarlo sin él.
    private static function puedeIrSinArchivo(string $entidad): bool
    {
        return in_array($entidad, [self::DEL_CONJUNTO, self::DE_LA_APP, self::DE_CONVIVENCIA], true);
    }

    /** @return list<string> */
    public function de(string $entidad, int $id): array
    {
        if (! $this->hayAlmacen()) {
            return [];
        }

        return array_values(DB::table('media_files')->where('entity_type', $entidad)->where('entity_id', $id)->orderBy('id')
            ->pluck('object_key')->map(fn ($k) => Storage::disk(self::DISCO)->temporaryUrl((string) $k, now()->addHour()))->all());
    }

    /** @return list<array{url: string, pdf: bool, name: string}> */
    public function conTipo(string $entidad, int $id): array
    {
        if (! $this->hayAlmacen()) {
            return [];
        }

        return array_values(DB::table('media_files')->where('entity_type', $entidad)->where('entity_id', $id)->orderBy('id')->get(['object_key', 'mime_type', 'original_name'])
            ->map(fn ($m) => ['url' => Storage::disk(self::DISCO)->temporaryUrl((string) $m->object_key, now()->addHour()), 'pdf' => $m->mime_type === 'application/pdf', 'name' => (string) $m->original_name])->all());
    }

    /** @return array<int, string> */
    public function llaves(string $entidad, int $id): array
    {
        return DB::table('media_files')->where('entity_type', $entidad)->where('entity_id', $id)->pluck('object_key', 'id')->map(fn ($k) => (string) $k)->all();
    }

    // El archivo se borra al confirmar: si algo falla, el anterior sigue ahí.
    /** @param  array<int, string>  $llaves */
    public function quitar(array $llaves): void
    {
        DB::table('media_files')->whereIn('id', array_keys($llaves))->delete();
        DB::afterCommit(fn () => $llaves === [] ? null : Storage::disk(self::DISCO)->delete(array_values($llaves)));
    }

    // Uno por uno y al disco: con todos en memoria, un mes grande tumbaría al servidor.
    /** @param  array<string, string>  $llaves  nombre dentro del zip => ruta en la nube */
    public function enZip(array $llaves): ?string
    {
        if (! $this->hayAlmacen()) {
            return null;
        }
        $ruta = (string) tempnam(sys_get_temp_dir(), 'comprobantes');
        $entraron = 0;
        foreach ($llaves as $nombre => $llave) {
            $contenido = Storage::disk(self::DISCO)->get($llave);
            if ($contenido === null) {
                continue;
            }
            $zip = new ZipArchive;
            if ($zip->open($ruta, $entraron === 0 ? ZipArchive::CREATE | ZipArchive::OVERWRITE : 0) !== true) {
                break;
            }
            $zip->addFromString($nombre, $contenido);
            $zip->setCompressionName($nombre, ZipArchive::CM_STORE);
            $zip->close();
            $entraron++;
        }
        if ($entraron === 0) {
            @unlink($ruta);

            return null;
        }

        return $ruta;
    }

    // Lo llama el comando diario: 90 días después de cerrado el caso, la foto sobra.
    public function podar(): int
    {
        $limite = now()->subDays(self::DIAS);
        $viejas = DB::table('media_files as m')->where(fn ($q) => $q
            ->where(fn ($w) => $w->where('m.entity_type', self::DEL_CONJUNTO)->whereExists(fn ($c) => $c->from('complex_cases as c')
                ->whereColumn('c.id', 'm.entity_id')->where('c.closed_at', '<', $limite)))
            ->orWhere(fn ($w) => $w->where('m.entity_type', self::DE_CONVIVENCIA)->whereExists(fn ($l) => $l->from('complex_incidents as l')
                ->whereColumn('l.id', 'm.entity_id')->where('l.closed_at', '<', $limite)))
            // Un pago sin revisar no tiene fecha de decisión: su comprobante no se toca.
            ->orWhere(fn ($w) => $w->where('m.entity_type', self::DE_UN_PAGO)->whereExists(fn ($p) => $p->from('complex_payments as p')
                ->whereColumn('p.id', 'm.entity_id')->where('p.decided_at', '<', $limite)))
            // Un gasto viejo anotado tarde también conserva su soporte un año.
            ->orWhere(fn ($w) => $w->where('m.entity_type', self::DE_UN_GASTO)->where('m.created_at', '<', now()->subYear())
                ->whereExists(fn ($g) => $g->from('complex_ledger_entries as g')->whereColumn('g.id', 'm.entity_id')->where('g.happened_on', '<', now()->subYear())))
            ->orWhere(fn ($w) => $w->where('m.entity_type', self::DE_UNA_ASAMBLEA)->whereExists(fn ($a) => $a->from('complex_assemblies as a')
                ->whereColumn('a.id', 'm.entity_id')->where('a.starts_at', '<', now()->subYear())))
            ->orWhere(fn ($w) => $w->where('m.entity_type', self::DE_LA_APP)->whereExists(fn ($s) => $s->from('support_requests as s')
                ->whereColumn('s.id', 'm.entity_id')->where('s.status', '>=', Pqrs::RESUELTO)->where('s.resolved_at', '<', $limite))))
            ->get(['m.id', 'm.object_key']);

        foreach ($viejas as $foto) {
            if ($this->hayAlmacen()) {
                Storage::disk(self::DISCO)->delete($foto->object_key);
            }
            DB::table('media_files')->where('id', $foto->id)->delete();
        }

        return $viejas->count();
    }

    private function hayAlmacen(): bool
    {
        return (bool) config('filesystems.disks.'.self::DISCO.'.key');
    }
}
