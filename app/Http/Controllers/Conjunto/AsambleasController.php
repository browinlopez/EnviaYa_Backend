<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\AjustesDeAsambleaRequest;
use App\Http\Requests\Conjunto\ApartamentosDeLaAsambleaRequest;
use App\Http\Requests\Conjunto\ArchivosDeLaAsambleaRequest;
use App\Http\Requests\Conjunto\AsistenciaDeLaAsambleaRequest;
use App\Http\Requests\Conjunto\CitarAsambleaRequest;
use App\Http\Requests\Conjunto\DecidirPoderRequest;
use App\Http\Requests\Conjunto\MotivoDelPagoRequest;
use App\Http\Requests\Conjunto\VotacionRequest;
use App\Http\Requests\User\VotoRequest;
use App\Services\Conjuntos\AsambleaDelConjunto;
use App\Services\Conjuntos\VotacionesDeLaAsamblea;
use App\Support\ActaEnWord;
use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

// Las asambleas del conjunto. Solo la administración: en portería no sale nada de esto.
class AsambleasController extends Controller
{
    public function __construct(private readonly AsambleaDelConjunto $asambleas, private readonly VotacionesDeLaAsamblea $votaciones) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->asambleas->lista($this->conjunto($request)));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $a = $this->asambleas->uno($this->conjunto($request), $id);

        return $a === null ? $this->noEsta() : response()->json(['data' => $a]);
    }

    public function ajustes(AjustesDeAsambleaRequest $request): JsonResponse
    {
        $this->asambleas->guardarAjustes($this->conjunto($request), $request->validated());

        return response()->json(['message' => 'Reglas guardadas.']);
    }

    public function citar(CitarAsambleaRequest $request): JsonResponse
    {
        try {
            $a = $this->asambleas->citar($this->conjunto($request), $this->quien($request), $request->validated(), array_values($request->file('documentos', [])));
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['message' => 'Asamblea citada.', 'id' => $a->id, 'pocos_dias' => $this->asambleas->citadaConPocosDias($a)], 201);
    }

    public function cambiar(CitarAsambleaRequest $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->asambleas->cambiar($this->conjunto($request), $id, $request->validated()), 'Citación actualizada.');
    }

    public function documentos(ArchivosDeLaAsambleaRequest $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->asambleas->agregarDocumentos($this->conjunto($request), $id, $this->quien($request), array_values($request->file('archivos'))), 'Documentos agregados.');
    }

    public function cancelar(MotivoDelPagoRequest $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->asambleas->cancelar($this->conjunto($request), $id, (string) $request->validated('motivo')), 'Asamblea cancelada.');
    }

    public function empezar(Request $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->asambleas->empezar($this->conjunto($request), $id), 'La asamblea empezó.');
    }

    public function terminar(Request $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->asambleas->terminar($this->conjunto($request), $id), 'La asamblea terminó.');
    }

    public function asistencia(AsistenciaDeLaAsambleaRequest $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->asambleas->anotarAsistencia($this->conjunto($request), $id, $request->validated()), $request->boolean('present') ? 'Asistencia anotada.' : 'Salida anotada.');
    }

    public function apartamentos(ApartamentosDeLaAsambleaRequest $request, int $id): JsonResponse
    {
        $lista = $this->asambleas->quienesEstan($this->conjunto($request), $id, $request->validated());

        return $lista === null ? $this->noEsta() : response()->json($lista);
    }

    public function poder(DecidirPoderRequest $request, int $id, int $poder): JsonResponse
    {
        return $this->hacer(fn () => $this->asambleas->decidirPoder($this->conjunto($request), $id, $poder, $this->quien($request), $request->boolean('aprobar'), $request->validated('motivo')), $request->boolean('aprobar') ? 'Poder aprobado.' : 'Poder rechazado.');
    }

    public function crearVotacion(VotacionRequest $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->votaciones->crear($this->conjunto($request), $id, $this->quien($request), $request->validated()), 'Votación creada.', 201);
    }

    public function corregirVotacion(VotacionRequest $request, int $id, int $votacion): JsonResponse
    {
        return $this->hacer(fn () => $this->votaciones->corregir($this->conjunto($request), $id, $votacion, $request->validated()), 'Votación corregida.');
    }

    public function abrirVotacion(Request $request, int $id, int $votacion): JsonResponse
    {
        return $this->hacer(fn () => $this->votaciones->abrir($this->conjunto($request), $id, $votacion), 'Votación abierta.');
    }

    public function cerrarVotacion(Request $request, int $id, int $votacion): JsonResponse
    {
        return $this->hacer(fn () => $this->votaciones->cerrar($this->conjunto($request), $id, $votacion), 'Votación cerrada.');
    }

    public function anularVotacion(MotivoDelPagoRequest $request, int $id, int $votacion): JsonResponse
    {
        return $this->hacer(fn () => $this->votaciones->anular($this->conjunto($request), $id, $votacion, (string) $request->validated('motivo')), 'Votación anulada.');
    }

    public function anotarVoto(VotoRequest $request, int $id, int $votacion): JsonResponse
    {
        return $this->hacer(fn () => $this->votaciones->anotar($this->conjunto($request), $id, $votacion, $this->quien($request), (int) $request->validated('unit_id'), (int) $request->validated('option')), 'Voto anotado.');
    }

    public function borradorDelActa(Request $request, int $id): Response|JsonResponse
    {
        try {
            $datos = $this->asambleas->paraElActa($this->conjunto($request), $id);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $datos === null ? $this->noEsta() : response(ActaEnWord::generar($datos), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'Content-Disposition' => 'attachment; filename="borrador-del-acta.docx"',
        ]);
    }

    public function publicarActa(ArchivosDeLaAsambleaRequest $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->asambleas->publicarActa($this->conjunto($request), $id, $this->quien($request), $request->file('archivos')[0]), 'Acta publicada.');
    }

    private function hacer(Closure $accion, string $mensaje, int $estado = 200): JsonResponse
    {
        try {
            $hecho = $accion();
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $hecho === null ? $this->noEsta()
            : response()->json(['message' => $mensaje] + ($hecho instanceof Model ? ['id' => $hecho->getKey()] : []), $estado);
    }

    private function noEsta(): JsonResponse
    {
        return response()->json(['message' => 'No está en tu conjunto.'], 404);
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
