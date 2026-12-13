<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\Domiciliary;
use App\Models\Operacion\DomiciliaryDocument;
use App\Services\MediaService;
use App\Support\ErrorParaElCliente;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * EL EQUIPO GESTIONA LOS PAPELES TIPADOS DE UN DOMICILIARIO DESDE EL PANEL.
 *
 * La tienda ya podía subir la cédula, el SOAT, etc. de SU domiciliario
 * (ver Negocio\DocumentosDelDomiciliarioController). Esto es lo mismo pero
 * desde administración, sin atarlo a una tienda: el panel ve y mantiene los
 * documentos de cualquier domiciliario, con su tipo, su número y su
 * vencimiento cuando lo lleva.
 *
 * REEMPLAZAR NO BORRA: subir uno del mismo tipo archiva el anterior
 * (`status = 0`), igual que en la tienda; el historial de papeles es lo que
 * se mira cuando algo sale mal en la calle. Eliminar también archiva: el
 * archivo queda en la carpeta de la persona, solo deja de estar vigente.
 *
 * El `{id}` de la ruta es el del domiciliario (`domiciliary_id`), igual que en
 * la ficha. El archivo se guarda en la carpeta de la PERSONA (`usuarios/<id>`),
 * que es donde vive toda su papelería.
 */
class DocumentosDomiciliarioApiController extends Controller
{
    /** Los tipos estandarizados que admite la plataforma. */
    public const TIPOS = ['cedula', 'licencia', 'soat', 'tecnomecanica', 'arl', 'eps'];

    /** Los que tienen fecha de vencimiento y sin ella no sirven para avisar. */
    public const CON_VENCIMIENTO = ['licencia', 'soat', 'tecnomecanica'];

    /** El nombre que ve la gente, por tipo. */
    public const ETIQUETAS = [
        'cedula' => 'Cédula',
        'licencia' => 'Licencia de conducción',
        'soat' => 'SOAT',
        'tecnomecanica' => 'Tecnomecánica',
        'arl' => 'ARL',
        'eps' => 'EPS',
    ];

    /**
     * El catálogo de tipos y los documentos vigentes del domiciliario.
     *
     * Devuelve el catálogo completo para que el panel pinte una fila por tipo
     * aunque todavía no se haya subido nada, y marque cuáles faltan.
     */
    public function index(MediaService $medios, int $id)
    {
        Domiciliary::findOrFail($id);

        $docs = DomiciliaryDocument::where('courier_id', $id)
            ->where('status', 1)
            ->get();

        // Una sola consulta por los archivos, no uno a uno dentro del map.
        $medias = DB::table('media_files')
            ->whereIn('id', $docs->pluck('media_id')->filter()->all())
            ->get()
            ->keyBy('id');

        return response()->json([
            'catalogo' => collect(self::TIPOS)->map(fn ($t) => [
                'type' => $t,
                'label' => self::ETIQUETAS[$t],
                'requires_expiry' => in_array($t, self::CON_VENCIMIENTO, true),
                'obligatorio' => in_array($t, DomiciliaryDocument::OBLIGATORIOS, true),
            ]),
            'documentos' => $docs->map(function (DomiciliaryDocument $d) use ($medias, $medios) {
                $m = $medias->get($d->media_id);

                return [
                    'id' => $d->id,
                    'type' => $d->type,
                    'number' => $d->number,
                    'issued_at' => optional($d->issued_at)->toDateString(),
                    'expires_at' => optional($d->expires_at)->toDateString(),
                    'situacion' => $d->situacion(),
                    'dias_restantes' => $d->diasRestantes(),
                    'notes' => $d->notes,
                    'media' => $m ? [
                        'id' => $m->id,
                        'name' => $m->original_name,
                        'mime' => $m->mime_type,
                        'size' => $m->size_bytes,
                        'url' => $medios->url($m->object_key),
                    ] : null,
                ];
            })->values(),
        ]);
    }

    /**
     * Sube (o reemplaza) un documento tipado del domiciliario.
     */
    public function store(Request $request, MediaService $medios, int $id)
    {
        $d = Domiciliary::with('user')->findOrFail($id);

        $datos = $request->validate([
            'type' => 'required|in:'.implode(',', self::TIPOS),
            'file' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:8192',
            'number' => 'nullable|string|max:60',
            'issued_at' => 'nullable|date|before_or_equal:today',
            /* `required_if` y no una regla a mano: Laravel no corre las reglas
               propias sobre un campo que no llegó, y así un SOAT sin fecha
               entraba igual. */
            'expires_at' => 'nullable|required_if:type,'.implode(',', self::CON_VENCIMIENTO).'|date|after:today',
        ], [
            'expires_at.required_if' => 'Ponle la fecha en que se vence.',
            'expires_at.after' => 'Esa fecha ya pasó: así el documento ya está vencido.',
            'issued_at.before_or_equal' => 'La fecha de expedición no puede ser futura.',
            'file.mimes' => 'Sube una foto (JPG, PNG o WEBP) o un PDF.',
            'file.max' => 'El archivo pesa más de 8 MB.',
        ]);

        if (! $medios->configurado()) {
            return response()->json([
                'message' => 'El almacenamiento de archivos no está configurado en el servidor.',
            ], 503);
        }

        try {
            $archivo = $medios->subir(
                'usuarios',
                $d->user_id,
                $d->user?->name,
                $request->file('file'),
                'documentos',
                $request->user()->user_id,
            );
        } catch (\RuntimeException $e) {
            return response()->json(['message' => ErrorParaElCliente::mensaje($e)], 422);
        }

        DB::transaction(function () use ($d, $datos, $archivo) {
            DomiciliaryDocument::where('courier_id', $d->id)
                ->where('type', DomiciliaryDocument::enV3($datos['type']))
                ->where('status', 1)
                ->update(['status' => 0]);

            DomiciliaryDocument::create([
                'domiciliary_id' => $d->id,
                'type' => $datos['type'],
                'number' => $datos['number'] ?? null,
                'issued_at' => $datos['issued_at'] ?? null,
                'expires_at' => $datos['expires_at'] ?? null,
                'media_id' => (int) $archivo['id'],
                'notes' => 'Lo cargó el equipo desde el panel.',
                'state' => 1,
            ]);
        });

        return response()->json(['message' => 'Documento guardado.'], 201);
    }

    /**
     * Archiva un documento vigente (no lo borra: el archivo queda en la
     * carpeta de la persona, solo deja de estar vigente).
     */
    public function destroy(int $id, int $docId)
    {
        $doc = DomiciliaryDocument::where('courier_id', $id)
            ->where('id', $docId)
            ->where('status', 1)
            ->firstOrFail();

        $doc->update(['state' => 0]);

        return response()->json(['message' => 'Documento archivado.']);
    }
}
