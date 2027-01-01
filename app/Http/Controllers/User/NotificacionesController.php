<?php

declare(strict_types=1);

namespace App\Http\Controllers\User;

use App\Http\Controllers\Concerns\ComprobarPertenencia;
use App\Http\Controllers\Controller;
use App\Http\Requests\User\MarcarAvisoLeidoRequest;
use App\Http\Resources\Usuario\AvisoResource;
use App\Models\Notification;
use App\Services\AvisosAtendidos;
use App\Support\PaginaOpcional;
use Illuminate\Http\Request;

class NotificacionesController extends Controller
{
    use ComprobarPertenencia;

    /*
     * LA CAMPANA
     *
     * Estos tres métodos estaban comentados enteros y no había ruta que llevara
     * a ellos, así que la tabla `notifications` llevaba desde el principio sin
     * usar y la pantalla de avisos de la app tenía la lista escrita a mano en
     * blanco.
     *
     * Se piden por el usuario en sesión y no por un `user_id` recibido: tal
     * como estaba escrito, bastaba mandar el número de otra persona para leer
     * sus avisos.
     */
    public function getNotifications(Request $request)
    {
        $yo = (int) $request->user()->user_id;
        AvisosAtendidos::visitasVencidas($yo);

        $avisos = Notification::where('user_id', $yo)
            ->where('status', 1)
            ->orderByDesc('notified_at')
            ->orderByDesc('id');
        // El número que va en la burbuja de la campana.
        $sinLeer = Notification::where('user_id', $yo)->where('status', 1)->whereRaw('is_read IS NOT TRUE')->count();

        // Con cursor, hacia atrás sin tope; el cursor no sabe comparar una fecha vacía (no hay ninguna).
        if (PaginaOpcional::pideTanda($request)) {
            return response()->json(PaginaOpcional::porCursor($request, $avisos->whereNotNull('notified_at'),
                fn (Notification $a) => (new AvisoResource($a))->resolve()) + ['unread' => $sinLeer]);
        }

        return response()->json([
            'notifications' => AvisoResource::collection($avisos->limit(50)->get())->resolve(),
            'unread' => $sinLeer,
        ]);
    }

    public function markNotificationAsRead(MarcarAvisoLeidoRequest $request)
    {
        $datos = $request->validated();

        $aviso = Notification::whereKey($datos['notification_id'])
            ->where('user_id', $request->user()->user_id)
            ->first();

        // Un aviso ajeno se responde igual que uno inexistente: no hay por qué
        // confirmarle a nadie que el número acertó.
        if (! $aviso) {
            return response()->json(['message' => 'Aviso no encontrado'], 404);
        }

        $aviso->read = true;
        $aviso->save();

        return response()->json(['message' => 'Aviso marcado como leído']);
    }

    public function markAllNotificationsAsRead(Request $request)
    {
        $cuantos = Notification::where('user_id', $request->user()->user_id)
            ->where(fn ($q) => $q->where('is_read', false)->orWhereNull('is_read'))
            ->update(['is_read' => true]);

        return response()->json(['message' => 'Avisos marcados', 'count' => $cuantos]);
    }
}
