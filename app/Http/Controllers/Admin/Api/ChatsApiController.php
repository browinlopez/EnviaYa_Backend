<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Events\MessageSent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\MensajeDeSoporteRequest;
use App\Http\Requests\Admin\ResumenDePreordenesRequest;
use App\Models\Chat\ChatParticipant;
use App\Models\Chat\Message;
use App\Queries\ChatsDelPanel;
use App\Queries\PreordenesDelPanel;
use App\Services\Avisos;
use App\Support\PaginaOpcional;
use App\Support\RangoDeFechas;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ChatsApiController extends Controller
{
    /**
     * El listado de conversaciones.
     *
     * LAS CONSULTAS VIVEN EN `App\Queries\ChatsDelPanel`, que es lo que §12
     * pide. Eran cuatro consultas cruzadas en memoria con tres agregados
     * dentro de este método; aquí queda lo que sí es del controlador:
     * responder.
     */
    public function chats(Request $request)
    {
        $panel = new ChatsDelPanel;
        [$filas, $meta] = PaginaOpcional::filas($request, $panel->consulta(RangoDeFechas::delPanel($request)));

        return response()->json(PaginaOpcional::lista($panel->completar($filas), $meta));
    }

    // Con `desde`/`hasta` manda el rango; `days` sigue sirviendo a quien no manda fechas.
    public function preordenes(ResumenDePreordenesRequest $request)
    {
        return response()->json((new PreordenesDelPanel)->resumen($request->dias(), RangoDeFechas::delPanel($request)));
    }

    public function preorden(int $id): JsonResponse
    {
        $detalle = (new PreordenesDelPanel)->detalle($id);

        abort_if($detalle === null, 404, 'La preorden no existe.');

        return response()->json($detalle);
    }

    public function chatMessages(Request $request, $chatId)
    {
        $chats = new ChatsDelPanel;

        abort_if(! $chats->existe($chatId), 404, 'La conversación no existe.');

        // Sin página, los últimos hasta el tope: una conversación larga no baja entera.
        if (! PaginaOpcional::pide($request)) {
            return response()->json($chats->ultimosMensajes($chatId, PaginaOpcional::TOPE));
        }

        [$filas, $meta] = PaginaOpcional::filas($request, $chats->consultaDeMensajes($chatId));

        return response()->json(PaginaOpcional::lista($chats->conRol($filas), $meta));
    }

    // La app no muestra quién escribe, solo «yo» u «el otro»: sin la etiqueta parecería del otro lado.
    public const ETIQUETA_SOPORTE = "Soporte VeciPa'Ya: ";

    public function mensajeDeSoporte(MensajeDeSoporteRequest $request, int $chatId): JsonResponse
    {
        abort_if(! (new ChatsDelPanel)->existe($chatId), 404, 'La conversación no existe.');

        $admin = $request->user();
        $texto = trim((string) $request->validated('content'));

        // Queda con la cuenta de quien escribe y Message lo audita: se sabe quién de la central fue.
        $clave = $request->filled('client_key') ? strtolower((string) $request->input('client_key')) : null;
        $buscar = fn () => $clave === null ? null : Message::where('user_id', $admin->user_id)->where('client_key', $clave)->first();
        $mensaje = $buscar();

        try {
            $mensaje ??= DB::transaction(fn () => Message::create([
                'chat_id' => $chatId,
                'user_id' => $admin->user_id,
                'role_id' => $admin->rol,
                'content' => self::ETIQUETA_SOPORTE.$texto,
                'client_key' => $clave,
                'created_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            // El mismo envío llegó dos veces a la vez: se devuelve el que alcanzó a guardarse.
            $mensaje = $buscar();
            abort_if($mensaje === null, 409, 'No se pudo enviar. Intenta otra vez.');
        }

        if (! $mensaje->wasRecentlyCreated) {
            return $this->enviado($mensaje);
        }

        try {
            broadcast(new MessageSent($mensaje));
        } catch (\Throwable $e) {
            Log::warning('No se pudo anunciar el mensaje de soporte', ['message_id' => $mensaje->message_id, 'error' => $e->getMessage()]);
        }

        $participantes = ChatParticipant::where('chat_id', $chatId)->pluck('user_id');
        foreach ($participantes as $userId) {
            Avisos::para(
                (int) $userId,
                'mensaje_nuevo',
                mb_strimwidth($texto, 0, 120, '…'),
                ['chat_id' => $chatId, 'remitente_id' => $admin->user_id, 'remitente_nombre' => "Soporte VeciPa'Ya", 'remitente_rol' => 4],
                titulo: "Soporte VeciPa'Ya",
            );
        }

        return $this->enviado($mensaje);
    }

    private function enviado(Message $mensaje): JsonResponse
    {
        return response()->json([
            'message' => 'Mensaje enviado a la conversación.',
            'data' => ['id' => $mensaje->message_id, 'content' => $mensaje->content, 'created_at' => $mensaje->created_at],
        ], 201);
    }

    /* ==================================================================
       AUDITORÍA
       ================================================================== */
}
