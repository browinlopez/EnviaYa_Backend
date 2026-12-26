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
