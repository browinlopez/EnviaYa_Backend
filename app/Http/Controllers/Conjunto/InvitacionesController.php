<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Exports\Conjunto\InvitacionesExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\BuscarInvitadoRequest;
use App\Http\Requests\Conjunto\InvitacionesDelConjuntoRequest;
use App\Models\Conjunto\InvitacionDeVisita;
use App\Models\Conjunto\RegistroDeVisita;
use App\Queries\InvitacionesDelConjunto;
use App\Services\Conjuntos\InvitacionesDeVisita;
use App\Support\Enmascarar;
use App\Support\FechaIso;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

// La administración ve el historial; el celador solo encuentra la cédula que tiene enfrente.
class InvitacionesController extends Controller
{
    private const POR_PAGINA = 25;

    // Tope del Excel: un año de un conjunto grande cabe de sobra.
    private const TOPE_DEL_EXCEL = 5000;

    public function index(InvitacionesDelConjuntoRequest $request): JsonResponse
    {
        $complexId = (int) $request->attributes->get('complex_id');
        $filtradas = InvitacionesDelConjunto::filtradas($complexId, $request->validated());
        $cifras = InvitacionesDelConjunto::cifras($filtradas);
        $porPagina = (int) ($request->validated('per_page') ?? self::POR_PAGINA);
        $pagina = (int) ($request->validated('page') ?? 1);

        return response()->json([
            'data' => InvitacionesDelConjunto::filas((clone $filtradas)->forPage($pagina, $porPagina)),
            'cifras' => $cifras,
            'torres' => DB::table('complex_visit_invitations as i')->join('complex_units as u', 'u.id', '=', 'i.complex_unit_id')
                ->join('complex_towers as t', 't.id', '=', 'u.tower_id')->where('i.complex_id', $complexId)
                ->distinct()->orderBy('t.code')->pluck('t.code'),
            'meta' => [
                'total' => $cifras['invitaciones'], 'page' => $pagina, 'per_page' => $porPagina,
                'last_page' => max(1, (int) ceil($cifras['invitaciones'] / $porPagina)),
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $i = InvitacionDeVisita::where('complex_id', (int) $request->attributes->get('complex_id'))->find($id);

        return $i
            ? response()->json(['data' => InvitacionesDelConjunto::personas($i)])
            : response()->json(['message' => 'Esa invitación no es de tu conjunto.'], 404);
    }

    public function excel(InvitacionesDelConjuntoRequest $request): BinaryFileResponse
    {
        $complexId = (int) $request->attributes->get('complex_id');
        $filtradas = InvitacionesDelConjunto::filtradas($complexId, $request->validated());

        return Excel::download(new InvitacionesExport(
            (string) DB::table('residential_complexes')->where('id', $complexId)->value('name'),
            InvitacionesDelConjunto::cifras($filtradas),
            InvitacionesDelConjunto::filas((clone $filtradas)->limit(self::TOPE_DEL_EXCEL)),
        ), 'visitas-del-conjunto-'.now()->toDateString().'.xlsx');
    }

    // Cédula exacta, de este conjunto y de hoy: no sirve para averiguar quién visita a quién.
    public function buscar(BuscarInvitadoRequest $request, InvitacionesDeVisita $invitaciones): JsonResponse
    {
        $documento = (string) $request->validated('document');
        $registros = $invitaciones->paraHoy((int) $request->attributes->get('complex_id'), $documento);
        $entradas = InvitacionesDeVisita::entradasDe($registros->pluck('id'));
        $nombres = DB::table('users')->whereIn('id', $registros->pluck('invitacion.user_id'))->pluck('name', 'id');

        return response()->json(['data' => $registros->map(function (RegistroDeVisita $r) use ($entradas, $nombres) {
            $entrada = $entradas[$r->id] ?? null;
            $adentro = $entrada !== null && $entrada->exited_at === null;

            return [
                'registration_id' => $r->id, 'name' => $r->name, 'document' => $r->document,
                'phone' => Enmascarar::ultimos4($r->phone), 'vehicle' => $r->vehicle, 'plate' => $r->plate,
                'tower' => $r->invitacion?->unit?->tower?->code, 'apartment' => $r->invitacion?->unit?->unit_code,
                'title' => $r->invitacion?->title, 'authorized_by' => $nombres[$r->invitacion?->user_id] ?? null,
                'inside' => $adentro, 'entered_at' => $adentro ? FechaIso::de($entrada->created_at) : null,
            ];
        })]);
    }
}
