<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\AdvertirMultaRequest;
use App\Http\Requests\Conjunto\AjustesDeMultasRequest;
use App\Http\Requests\Conjunto\ImponerMultaRequest;
use App\Http\Requests\Conjunto\MotivoDelPagoRequest;
use App\Http\Requests\Conjunto\ResolverApelacionRequest;
use App\Models\Conjunto\ComplexFineSetting;
use App\Models\Conjunto\ComplexIncident;
use App\Services\Conjuntos\MultasDelConjunto;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Las multas salen de un llamado. Solo la administración, y solo si el conjunto las prendió.
class MultasController extends Controller
{
    public function __construct(private readonly MultasDelConjunto $multas) {}

    public function ajustes(Request $request): JsonResponse
    {
        return response()->json(['data' => ComplexFineSetting::de($this->conjunto($request))->ficha()]);
    }

    public function guardarAjustes(AjustesDeMultasRequest $request): JsonResponse
    {
        $a = $this->multas->guardarAjustes($this->conjunto($request), $request->validated());

        return response()->json(['message' => $a->is_on ? 'Guardado. Ya puedes usar las multas.' : 'Guardado. Las multas están apagadas.']);
    }

    public function advertir(AdvertirMultaRequest $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->multas->advertir($this->conjunto($request), $id, trim((string) $request->validated('rule'))), 'Le avisamos al apartamento y ya corre su plazo para responder.');
    }

    public function imponer(ImponerMultaRequest $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->multas->imponer($this->conjunto($request), $id, (int) $request->user()->getKey(), $request->validated()), 'Multa anotada. Se cobra cuando quede en firme.');
    }

    public function resolver(ResolverApelacionRequest $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->multas->resolver($this->conjunto($request), $id, $request->validated()), 'Apelación resuelta. Ya le avisamos al apartamento.');
    }

    public function anular(MotivoDelPagoRequest $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->multas->anular($this->conjunto($request), $id, (string) $request->validated('motivo')), 'Multa anulada.');
    }

    /** @param  Closure(): ?ComplexIncident  $que */
    private function hacer(Closure $que, string $mensaje): JsonResponse
    {
        try {
            $l = $que();
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $l ? response()->json(['message' => $mensaje]) : response()->json(['message' => 'Ese llamado no es de tu conjunto.'], 404);
    }

    private function conjunto(Request $request): int
    {
        return (int) $request->attributes->get('complex_id');
    }
}
