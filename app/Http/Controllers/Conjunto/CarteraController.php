<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Exports\Conjunto\FilasPorCorregir;
use App\Exports\Conjunto\PlantillaDeCartera;
use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\AjustesDeCarteraRequest;
use App\Http\Requests\Conjunto\CarteraDelConjuntoRequest;
use App\Http\Requests\Conjunto\CorteDeCarteraRequest;
use App\Http\Requests\Conjunto\RenglonDeCarteraRequest;
use App\Http\Requests\Conjunto\SubirCarteraRequest;
use App\Services\Conjuntos\CarteraDelConjunto;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

// La cartera la lleva y la ve solo la administración. En portería no sale nada de esto.
class CarteraController extends Controller
{
    public function __construct(private readonly CarteraDelConjunto $cartera) {}

    public function index(CarteraDelConjuntoRequest $request): JsonResponse
    {
        return response()->json($this->cartera->lista($this->conjunto($request), $request->validated()));
    }

    public function plantilla(): BinaryFileResponse
    {
        return Excel::download(new PlantillaDeCartera, 'plantilla-cartera.xlsx');
    }

    // Responde de una vez; el resultado llega como aviso y en `cargas/{id}`.
    public function subir(SubirCarteraRequest $request): JsonResponse
    {
        try {
            $carga = $this->cartera->recibir($this->conjunto($request), $this->quien($request), $request->file('archivo'),
                $request->boolean('agregar') ? null : (string) $request->validated('corte'));
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json([
            'message' => 'Recibimos tu archivo. Puedes seguir trabajando: te avisamos cuando termine.', 'data' => CarteraDelConjunto::fichaDeLaCarga($carga),
        ], 202);
    }

    public function carga(Request $request, int $id): JsonResponse
    {
        $carga = $this->cartera->carga($this->conjunto($request), $id);

        return $carga ? response()->json(['data' => CarteraDelConjunto::fichaDeLaCarga($carga)]) : $this->noEsta();
    }

    public function porCorregir(Request $request, int $id): BinaryFileResponse|JsonResponse
    {
        $carga = $this->cartera->carga($this->conjunto($request), $id);

        return $carga && $carga->errors !== []
            ? Excel::download(new FilasPorCorregir($carga->errors), 'cartera-por-corregir.xlsx')
            : response()->json(['message' => 'Esa carga no tiene filas por corregir.'], 404);
    }

    public function agregar(RenglonDeCarteraRequest $request): JsonResponse
    {
        try {
            $this->cartera->agregar($this->conjunto($request), $this->quien($request), $request->validated());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['message' => 'Agregado a la cartera.'], 201);
    }

    public function corregir(RenglonDeCarteraRequest $request, int $id): JsonResponse
    {
        try {
            $hecho = $this->cartera->corregir($this->conjunto($request), $id, $request->validated());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $hecho ? response()->json(['message' => 'Corregido.']) : $this->noEsta();
    }

    public function quitar(Request $request, int $id): JsonResponse
    {
        return $this->cartera->quitar($this->conjunto($request), $id) ? response()->json(['message' => 'Quitado de la cartera.']) : $this->noEsta();
    }

    public function cortes(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->cartera->cortes($this->conjunto($request))]);
    }

    public function empezarCorte(CorteDeCarteraRequest $request): JsonResponse
    {
        try {
            $corte = $this->cartera->empezarCorte($this->conjunto($request), $this->quien($request), (string) $request->validated('corte'), $request->boolean('copiar'));
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['message' => 'Corte nuevo. El anterior quedó en el histórico.', 'id' => $corte->id], 201);
    }

    public function usarCorte(Request $request, int $id): JsonResponse
    {
        $corte = $this->cartera->usarCorte($this->conjunto($request), $id);

        return $corte ? response()->json(['message' => 'Ese corte ya es el vigente: es el que ven los vecinos.']) : $this->noEsta();
    }

    public function ajustes(AjustesDeCarteraRequest $request): JsonResponse
    {
        $si = $request->boolean('arrendatarios_la_ven');
        $this->cartera->dejarVerALosArrendatarios($this->conjunto($request), $si);

        return response()->json(['message' => $si ? 'Ahora la ven todos los que viven en el apartamento.' : 'Ahora solo la ven los propietarios.']);
    }

    public function retirar(Request $request): JsonResponse
    {
        $this->cartera->retirar($this->conjunto($request));

        return response()->json(['message' => 'Cartera retirada. Ningún vecino la ve; queda en el histórico.']);
    }

    private function noEsta(): JsonResponse
    {
        return response()->json(['message' => 'No está en la cartera vigente de tu conjunto.'], 404);
    }

    private function quien(Request $request): int
    {
        return (int) $request->user()->getKey();
    }

    private function conjunto(Request $request): int
    {
        return (int) $request->attributes->get('complex_id');
    }
}
