<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\EnlaceDeVisitaCerrado;
use App\Http\Requests\Landing\ConsultarVisitaRequest;
use App\Http\Requests\Landing\RegistrarVisitaRequest;
use App\Services\Conjuntos\InvitacionesDeVisita;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

// Lo llama el formulario de la web, sin sesión. No dice quién invitó ni quién más va.
class RegistroDeVisitaController extends Controller
{
    public function __construct(private readonly InvitacionesDeVisita $invitaciones) {}

    // POST aunque solo consulte: en la dirección, el código quedaría en los registros del servidor.
    public function consultar(ConsultarVisitaRequest $request): JsonResponse
    {
        $codigo = (string) $request->validated('codigo');

        try {
            $i = $this->invitaciones->abierta($codigo);
        } catch (EnlaceDeVisitaCerrado $e) {
            return $this->cerrado($e);
        }

        return response()->json([
            'conjunto' => DB::table('residential_complexes')->where('id', $i->complex_id)->value('name'),
            'torre' => $i->unit?->tower?->code, 'apartamento' => $i->unit?->unit_code,
            'fecha' => $i->visit_date->toDateString(), 'titulo' => $i->title,
        ]);
    }

    public function registrar(RegistrarVisitaRequest $request): JsonResponse
    {
        // La trampa contesta que sí y no guarda, como en los demás formularios de la web.
        if (blank($request->input('empresa'))) {
            try {
                $this->invitaciones->registrar((string) $request->validated('codigo'), $request->datos());
            } catch (EnlaceDeVisitaCerrado $e) {
                return $this->cerrado($e);
            }
        }

        return response()->json(['message' => 'Listo. En la portería di tu número de cédula.'], 201);
    }

    private function cerrado(EnlaceDeVisitaCerrado $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'reason' => $e->motivo], $e->estado);
    }
}
