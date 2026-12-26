<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DocumentoRequest;
use App\Http\Resources\Sst\DocumentoDelDomiciliarioResource;
use App\Models\Operacion\DomiciliaryDocument;
use App\Support\PeriodoDelListado;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DocumentosApiController extends Controller
{
    /**
     * Documentos con su situación calculada, y el resumen del tablero.
     *
     * Se devuelve `summary` aparte porque los contadores tienen que ser del
     * TOTAL y no de lo que se esté filtrando: el número de vencidos no puede
     * cambiar porque alguien buscó un nombre.
     */
    public function documentos(Request $request)
    {
        $q = DomiciliaryDocument::query()
            ->leftJoin('couriers as d', 'd.id', '=', 'courier_documents.courier_id')
            ->leftJoin('users as u', 'u.id', '=', 'd.user_id')
            ->orderByRaw('CASE WHEN courier_documents.expiration_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('courier_documents.expiration_date');

        if ($request->filled('domiciliary_id')) {
            $q->where('courier_documents.courier_id', (int) $request->query('domiciliary_id'));
        }

        if ($request->filled('type')) {
            $q->where('courier_documents.type', DomiciliaryDocument::enV3((string) $request->query('type')));
        }

        // Fecha en que se cargó el documento.
        PeriodoDelListado::aplicar($q, PeriodoDelListado::leer($request), 'courier_documents.created_at');

        $filas = $q->get([
            'courier_documents.*',
            'u.name as domiciliary_name',
            'u.phone as domiciliary_phone',
        ]);

        return response()->json([
            'data' => DocumentoDelDomiciliarioResource::collection($filas)->resolve(),
            'summary' => $this->resumenDocumentos(),
        ]);
    }

    private function resumenDocumentos(): array
    {
        $vigentes = DomiciliaryDocument::where('status', 1)->get();

        $porSituacion = $vigentes->groupBy(fn (DomiciliaryDocument $d) => $d->situacion())
            ->map->count();

        /*
         * Domiciliarios activos a los que les falta algún documento obligatorio.
         * Es la pregunta que SST tiene que poder responder en un vistazo: quién
         * está rodando sin papeles.
         */
        $activos = DB::table('couriers')->where('status', 1)->pluck('id');

        // Una sola consulta: los tipos vigentes de cada domiciliario activo, en vez de una por persona.
        $tipos = DomiciliaryDocument::where('status', 1)->whereIn('courier_id', $activos)->get(['courier_id', 'type'])
            ->groupBy('courier_id')->map(fn ($docs) => $docs->pluck('type')->all());

        $sinCompletar = $activos
            ->filter(fn ($id) => array_diff(DomiciliaryDocument::OBLIGATORIOS, $tipos[$id] ?? []) !== [])
            ->count();

        return [
            'vencidos' => (int) ($porSituacion['vencido'] ?? 0),
            'por_vencer' => (int) ($porSituacion['por_vencer'] ?? 0),
            'vigentes' => (int) ($porSituacion['vigente'] ?? 0),
            'sin_vencimiento' => (int) ($porSituacion['sin_vencimiento'] ?? 0),
            'domiciliarios_incompletos' => $sinCompletar,
            'domiciliarios_activos' => $activos->count(),
            'aviso_dias' => DomiciliaryDocument::AVISO_DIAS,
            'obligatorios' => DomiciliaryDocument::OBLIGATORIOS,
        ];
    }

    public function storeDocumento(DocumentoRequest $request)
    {
        $d = DomiciliaryDocument::create($request->validated());

        return response()->json(['message' => 'Documento registrado.', 'id' => $d->id], 201);
    }

    public function updateDocumento(Request $request, $id)
    {
        $d = DomiciliaryDocument::findOr($id, fn () => abort(404, 'El documento no existe.'));

        /*
         * EN LINEA Y NO EN UN FormRequest, a proposito: la busqueda de arriba
         * contesta 404 cuando el registro no existe, y eso tiene que ir ANTES
         * que un error de validacion. Las reglas no se repiten: se piden a
         * `DocumentoRequest` en modo parcial.
         */
        $d->update($request->validate(DocumentoRequest::reglas(parcial: true)));

        return response()->json(['message' => 'Documento actualizado.']);
    }

    public function deleteDocumento($id)
    {
        $d = DomiciliaryDocument::findOr($id, fn () => abort(404, 'El documento no existe.'));

        $d->delete();

        return response()->json(['message' => 'Documento eliminado.']);
    }

    /* ==================================================================
       SST · INCIDENTES
       ================================================================== */
}
