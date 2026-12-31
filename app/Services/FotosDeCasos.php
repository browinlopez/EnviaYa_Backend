<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operacion\Pqrs;
use App\Support\ExtensionSegura;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// Fotos de una PQRS: privadas, con enlaces de una hora; se borran 90 días después de cerrada.
final class FotosDeCasos
{
    public const DEL_CONJUNTO = 'complex_case';

    public const DE_LA_APP = 'support_request';

    public const DE_CONVIVENCIA = 'complex_incident';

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
            throw new DomainException('Ahora no podemos guardar fotos. Envíalo sin fotos.');
        }

        foreach ($fotos as $i => $foto) {
            $ruta = "casos/{$entidad}/".now()->format('Y-m')."/{$id}-".Str::lower(Str::random(16)).'.'.ExtensionSegura::de($foto, 'jpg');
            $quedo = Storage::disk(self::DISCO)->put($ruta, (string) file_get_contents($foto->getRealPath()), ['ContentType' => $foto->getMimeType()]);
            if (! $quedo) {
                throw new DomainException('No pudimos guardar las fotos. Inténtalo otra vez o envíalo sin fotos.');
            }
            DB::table('media_files')->insert([
                'entity_type' => $entidad, 'entity_id' => $id, 'type' => 'foto', 'object_key' => $ruta,
                'original_name' => Str::limit($foto->getClientOriginalName(), 150, ''), 'mime_type' => $foto->getMimeType(),
                'size_bytes' => $foto->getSize(), 'is_primary' => $i === 0, 'uploaded_by' => $porQuien,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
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

    // Lo llama el comando diario: 90 días después de cerrado el caso, la foto sobra.
    public function podar(): int
    {
        $limite = now()->subDays(self::DIAS);
        $viejas = DB::table('media_files as m')->where(fn ($q) => $q
            ->where(fn ($w) => $w->where('m.entity_type', self::DEL_CONJUNTO)->whereExists(fn ($c) => $c->from('complex_cases as c')
                ->whereColumn('c.id', 'm.entity_id')->where('c.closed_at', '<', $limite)))
            ->orWhere(fn ($w) => $w->where('m.entity_type', self::DE_CONVIVENCIA)->whereExists(fn ($l) => $l->from('complex_incidents as l')
                ->whereColumn('l.id', 'm.entity_id')->where('l.closed_at', '<', $limite)))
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
