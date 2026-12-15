<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\GuardarExcepcionDeHorarioRequest;
use App\Http\Requests\Negocio\GuardarHorarioRequest;
use App\Models\Business;
use App\Services\Negocios\HorarioDelNegocio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Endpoint propio y no un campo de `/negocio/me`: la ficha reenvía el formulario entero.
class HorarioDelNegocioController extends Controller
{
    public function __construct(private readonly HorarioDelNegocio $horario) {}

    public function ver(Request $request): JsonResponse
    {
        return response()->json($this->estado($request->attributes->get('negocio')));
    }

    public function guardar(GuardarHorarioRequest $request): JsonResponse
    {
        /** @var Business $negocio */
        $negocio = $request->attributes->get('negocio');

        $this->horario->guardar((int) $negocio->getKey(), $request->validated()['semana']);

        $estado = $this->estado($negocio->fresh());

        // Dice qué pasa y no solo «guardado»: quien acaba de cerrarse tiene que enterarse ya.
        return response()->json(['message' => $this->mensaje($estado, 'Horario guardado.')] + $estado);
    }

    public function ponerExcepcion(GuardarExcepcionDeHorarioRequest $request): JsonResponse
    {
        /** @var Business $negocio */
        $negocio = $request->attributes->get('negocio');
        $datos = $request->validated();

        $this->horario->ponerExcepcion(
            (int) $negocio->getKey(),
            $datos['fecha'],
            (bool) $datos['cerrado'],
            $datos['abre'] ?? null,
            $datos['cierra'] ?? null,
            $datos['motivo'] ?? null,
        );

        $estado = $this->estado($negocio->fresh());

        return response()->json(['message' => $this->mensaje($estado, 'Día guardado.')] + $estado);
    }

    // La fecha va en la ruta porque en la tabla el día es la clave: no hay dos.
    public function quitarExcepcion(Request $request, string $fecha): JsonResponse
    {
        /** @var Business $negocio */
        $negocio = $request->attributes->get('negocio');

        if (! $this->horario->quitarExcepcion((int) $negocio->getKey(), $fecha)) {
            return response()->json(['message' => 'Ese día no tenía nada distinto.'], 404);
        }

        $estado = $this->estado($negocio->fresh());

        return response()->json(['message' => 'Ese día vuelve a seguir tu horario de siempre.'] + $estado);
    }

    /* El comprador no ve el interruptor del tendero: con eso ya decide a qué hora pedir. */
    public function verDelComprador(int $id): JsonResponse
    {
        $negocio = Business::query()->findOrFail($id);

        return response()->json([
            'configurado' => $this->horario->tieneHorario($id),
            'zona' => $negocio->timezone,
            'semana' => $this->horario->semana($id),
            'excepciones' => $this->horario->excepciones($id),
            'abre_de_nuevo' => $this->horario->abreDespuesDe($negocio)?->toIso8601String(),
            // Sin esto la hoja de programar caía a 7:00–21:00 y ofrecía horas que el cobro rechaza.
            'dias' => $this->horario->diasResueltos($negocio),
        ]);
    }

    // La misma forma en las cuatro rutas para repintar sin volver a pedir.
    /** @return array<string, mixed> */
    private function estado(Business $negocio): array
    {
        $id = (int) $negocio->getKey();

        return [
            // En false la pantalla dice «siempre abierta», no «cerrado todos los días».
            'configurado' => $this->horario->tieneHorario($id),
            'zona' => $negocio->timezone,
            'semana' => $this->horario->semana($id),
            'excepciones' => $this->horario->excepciones($id),
            // Por separado: si cerró el horario se edita el horario; si fue la pausa, se reanuda.
            'abierto_por_horario' => $negocio->abierto_por_horario,
            'interruptor_encendido' => $negocio->interruptor_encendido,
            'recibiendo_ahora' => $negocio->recibiendo_ahora,
            'abre_de_nuevo' => $this->horario->abreDespuesDe($negocio)?->toIso8601String(),
        ];
    }

    /** @param array<string, mixed> $estado */
    private function mensaje(array $estado, string $hecho): string
    {
        // Corto a propósito: el aviso del panel corta a unos 40 caracteres.
        if ($estado['recibiendo_ahora']) {
            return "{$hecho} Estás abierto.";
        }

        if (! $estado['interruptor_encendido']) {
            return "{$hecho} Sigues en pausa.";
        }

        if ($estado['abre_de_nuevo'] === null) {
            return "{$hecho} Ojo: así no vuelves a abrir.";
        }

        return "{$hecho} Ahora estás cerrado.";
    }
}
