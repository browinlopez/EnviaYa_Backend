<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Conjunto\CarteleraController;
use App\Http\Controllers\Conjunto\CeladoresController;
use App\Http\Controllers\Conjunto\PaquetesController;
use App\Http\Controllers\Conjunto\PorteriaController;
use App\Http\Controllers\Conjunto\TurnosController;
use App\Http\Controllers\Conjunto\ZonasController;
use App\Http\Controllers\Controller;
use App\Models\Conjunto\ComplexStaff;
use App\Models\Conjunto\SolicitudDeEntrada;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

// El panel entra a un conjunto como su administrador: los mismos controladores, las mismas reglas.
class OperacionDelConjuntoApiController extends Controller
{
    public function cartelera(Request $request, int $id): Response
    {
        return $this->comoAdministrador($request, $id, [CarteleraController::class, 'index']);
    }

    public function retirarComunicado(Request $request, int $id, int $comunicado): Response
    {
        return $this->comoAdministrador($request, $id, [CarteleraController::class, 'retirar'], ['id' => $comunicado]);
    }

    public function editarComunicado(Request $request, int $id, int $comunicado): Response
    {
        return $this->comoAdministrador($request, $id, [CarteleraController::class, 'editar'], ['id' => $comunicado]);
    }

    public function paquetes(Request $request, int $id): Response
    {
        return $this->comoAdministrador($request, $id, [PaquetesController::class, 'index']);
    }

    public function zonas(Request $request, int $id): Response
    {
        return $this->comoAdministrador($request, $id, [ZonasController::class, 'index']);
    }

    public function reservas(Request $request, int $id): Response
    {
        return $this->comoAdministrador($request, $id, [ZonasController::class, 'reservas']);
    }

    public function celadores(Request $request, int $id): Response
    {
        return $this->comoAdministrador($request, $id, [CeladoresController::class, 'celadores']);
    }

    public function crearCelador(Request $request, int $id): Response
    {
        return $this->comoAdministrador($request, $id, [CeladoresController::class, 'crearCelador']);
    }

    // Activar, desactivar o poner clave provisional: la cambia en su primera entrada.
    public function cambiarCelador(Request $request, int $id, int $celador): Response
    {
        return $this->comoAdministrador($request, $id, [CeladoresController::class, 'cambiarCelador'], ['id' => $celador]);
    }

    public function entradas(Request $request, int $id): Response
    {
        return $this->comoAdministrador($request, $id, [PorteriaController::class, 'entradas']);
    }

    // Quién pidió entrar, a qué apartamento y quién lo autorizó o rechazó; las más nuevas primero.
    public function autorizaciones(Request $request, int $id): JsonResponse
    {
        abort_unless(DB::table('residential_complexes')->where('id', $id)->exists(), 404, 'Conjunto no encontrado.');
        $estados = array_flip(SolicitudDeEntrada::ESTADOS);

        $pagina = DB::table('complex_entry_requests as r')
            ->leftJoin('complex_units as u', 'u.id', '=', 'r.complex_unit_id')
            ->leftJoin('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->leftJoin('users as p', 'p.id', '=', 'r.requested_by')
            ->leftJoin('users as a', 'a.id', '=', 'r.answered_by')
            ->where('r.complex_id', $id)
            ->orderByDesc('r.created_at')->orderByDesc('r.id')
            ->paginate(30, [
                'r.id', 'r.visitor_name', 'r.kind', 'r.status', 'r.residents_notified', 'r.created_at',
                'r.answered_at', 't.code as tower', 'u.unit_code as apartment',
                'p.name as requested_by_name', 'a.name as answered_by_name',
            ]);

        $pagina->getCollection()->transform(fn ($r) => [
            'id' => (int) $r->id,
            'visitor_name' => $r->visitor_name,
            'kind' => $r->kind,
            'state' => $estados[$r->status] ?? $r->status,
            'tower' => $r->tower,
            'apartment' => $r->apartment,
            'residents_notified' => (int) $r->residents_notified,
            'requested_by_name' => $r->requested_by_name,
            'answered_by_name' => $r->answered_by_name,
            'created_at' => $r->created_at,
            'answered_at' => $r->answered_at,
        ]);

        return response()->json($pagina);
    }

    public function turnos(Request $request, int $id): Response
    {
        return $this->comoAdministrador($request, $id, [TurnosController::class, 'index']);
    }

    public function historialDelCelador(Request $request, int $id, int $celador): Response
    {
        return $this->comoAdministrador($request, $id, [CeladoresController::class, 'historial'], ['id' => $celador]);
    }

    /**
     * @param  array{0: class-string, 1: string}  $accion
     * @param  array<string, mixed>  $parametros
     */
    private function comoAdministrador(Request $request, int $id, array $accion, array $parametros = []): Response
    {
        abort_unless(DB::table('residential_complexes')->where('id', $id)->exists(), 404, 'Conjunto no encontrado.');
        $request->attributes->set('complex_id', $id);
        $request->attributes->set('complex_role', ComplexStaff::DUENO);

        $respuesta = app()->call([app($accion[0]), $accion[1]], $parametros);

        return $respuesta instanceof Response ? $respuesta : response()->json($respuesta);
    }
}
