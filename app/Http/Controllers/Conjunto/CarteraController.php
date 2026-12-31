<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Exports\Conjunto\PlantillaDeCartera;
use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\AjustesDeCarteraRequest;
use App\Http\Requests\Conjunto\CarteraDelConjuntoRequest;
use App\Http\Requests\Conjunto\RevisarCarteraRequest;
use App\Http\Requests\Conjunto\SubirCarteraRequest;
use App\Services\Conjuntos\CarteraDelConjunto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

// La cartera la sube y la ve solo la administración. En portería no sale nada de esto.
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

    // No guarda nada: solo dice qué filas están bien y cuáles no.
    public function revisar(RevisarCarteraRequest $request): JsonResponse
    {
        $r = $this->leer($request, $request->file('archivo'));

        return $r === null ? $this->ilegible() : response()->json(['errores' => $r['errores'], 'resumen' => $r['resumen']]);
    }

    public function subir(SubirCarteraRequest $request): JsonResponse
    {
        $r = $this->leer($request, $request->file('archivo'));
        if ($r === null) {
            return $this->ilegible();
        }
        if ($r['errores'] !== []) {
            return response()->json(['message' => 'El archivo tiene filas por corregir. No se guardó nada.', 'errores' => $r['errores'], 'resumen' => $r['resumen']], 422);
        }
        $this->cartera->guardar($this->conjunto($request), (int) $request->user()->getKey(), (string) $request->validated('corte'), $r['filas']);

        return response()->json(['message' => 'Cartera actualizada. Reemplazó a la anterior.', 'resumen' => $r['resumen']]);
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

        return response()->json(['message' => 'Cartera retirada. Ningún vecino la ve.']);
    }

    /** @return array{filas: list<array{torre: string, apartamento: string, concepto: string, periodo: string, saldo: float}>, errores: list<array{fila: int, motivo: string}>, resumen: array<string, mixed>}|null */
    private function leer(Request $request, UploadedFile $archivo): ?array
    {
        // La librería reconoce el formato por la extensión, y el temporal de PHP no la trae.
        $ruta = $archivo->getRealPath().'.'.strtolower($archivo->getClientOriginalExtension());
        try {
            copy((string) $archivo->getRealPath(), $ruta);

            return $this->cartera->revisar($this->conjunto($request), $ruta);
        } catch (Throwable $e) {
            report($e);

            return null;
        } finally {
            @unlink($ruta);
        }
    }

    private function ilegible(): JsonResponse
    {
        return response()->json(['message' => 'No pudimos leer el archivo. Guárdalo como Excel (.xlsx) y prueba otra vez.'], 422);
    }

    private function conjunto(Request $request): int
    {
        return (int) $request->attributes->get('complex_id');
    }
}
