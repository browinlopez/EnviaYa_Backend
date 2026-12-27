<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\HorarioDiarioRequest;
use App\Http\Requests\Admin\MensajeDiarioRequest;
use App\Models\Marketing\DailyPushMessage;
use App\Models\Marketing\DailyPushSlot;
use App\Services\Push\MensajesDeTodosLosDias;

// Marketing › Notificaciones: los tres horarios de todos los días y sus textos.
class MensajesDeTodosLosDiasController extends Controller
{
    public function index(MensajesDeTodosLosDias $mensajes)
    {
        return response()->json(['data' => $mensajes->listado()]);
    }

    public function horario(HorarioDiarioRequest $request, int $id)
    {
        $slot = DailyPushSlot::findOr($id, fn () => abort(404, 'El horario no existe.'));
        $slot->update($request->validated() + ['updated_by' => $request->user()?->getKey()]);

        return response()->json(['message' => 'Horario guardado.']);
    }

    public function crear(MensajeDiarioRequest $request, int $id)
    {
        abort_unless(DailyPushSlot::whereKey($id)->exists(), 404, 'El horario no existe.');
        $m = DailyPushMessage::create($request->validated() + ['slot_id' => $id, 'created_by' => $request->user()?->getKey()]);

        return response()->json(['message' => 'Mensaje agregado.', 'id' => $m->id], 201);
    }

    public function editar(MensajeDiarioRequest $request, int $id)
    {
        $m = DailyPushMessage::findOr($id, fn () => abort(404, 'El mensaje no existe.'));
        $m->update($request->validated());

        return response()->json(['message' => 'Mensaje guardado.']);
    }

    public function borrar(int $id)
    {
        $m = DailyPushMessage::findOr($id, fn () => abort(404, 'El mensaje no existe.'));
        $m->delete();

        return response()->json(['message' => 'Mensaje quitado.']);
    }
}
