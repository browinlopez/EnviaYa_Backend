<?php

declare(strict_types=1);

namespace App\Http\Controllers\Soporte;

use App\Http\Controllers\Controller;
use App\Http\Requests\Soporte\RadicarPqrsRequest;
use App\Models\Operacion\Pqrs;
use App\Models\Order\OrdersSales;
use App\Services\FotosDeCasos;
use App\Services\NegocioDelUsuario;
use App\Services\RadicacionDePqrs;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * PEDIR AYUDA DESDE LA APP.
 *
 * Hasta ahora, a quien le llegaba un pedido mal —o le cobraban dos veces, o el
 * domiciliario no aparecía— no tenía a dónde escribir: la app no ofrecía
 * ningún camino y la bandeja de PQRS del panel solo se llenaba desde adentro.
 * El reclamo terminaba en el WhatsApp personal de alguien, sin plazo, sin
 * radicado y sin que nadie más pudiera retomarlo.
 *
 * Esto radica en la MISMA bandeja que usa el equipo, con su código y su plazo.
 * El canal queda marcado como `app` para poder medir por dónde llega el ruido.
 *
 * Quien escribe está autenticado, así que el nombre, el correo y el teléfono
 * salen de su cuenta y no de lo que teclee: un reclamo que dice ser de otra
 * persona no sirve para nada.
 */
class AyudaDesdeLaAppController extends Controller
{
    public function store(RadicarPqrsRequest $request, RadicacionDePqrs $radicacion, FotosDeCasos $fotos)
    {
        $datos = $request->validated();

        $usuario = $request->user();

        /*
         * El pedido, solo si es suyo.
         *
         * Sin esto bastaría con probar números para colgar un reclamo del
         * pedido de otra persona, y el caso llegaría al panel señalando a una
         * tienda y a un domiciliario que no tuvieron nada que ver.
         */
        $pedido = null;
        if (! empty($datos['order_id'])) {
            $pedido = OrdersSales::with('buyer')->find($datos['order_id']);

            /* Es suyo si lo compró él, o si es de una tienda de la que es
               dueño: el tendero también reporta problemas con sus pedidos
               —un cobro, un domiciliario— desde su panel. */
            $esDeSuTienda = $pedido
                && app(NegocioDelUsuario::class)->administra((int) $usuario->user_id, $pedido->busines_id);

            if (! $pedido || ((int) ($pedido->buyer->user_id ?? 0) !== (int) $usuario->user_id && ! $esDeSuTienda)) {
                return response()->json([
                    'message' => 'Ese pedido no es tuyo.',
                ], 403);
            }
        }

        // El radicado, la prioridad y el plazo: `RadicacionDePqrs`, el mismo
        // camino que usan las solicitudes que nacen de una pantalla.
        $caso = [
            'type' => $datos['type'],
            'order_id' => $pedido?->orderSales_id,
            // Con el pedido delante, el caso ya sabe a qué tienda y a qué
            // domiciliario mirar: es la mitad del trabajo de quien lo atienda.
            'business_id' => $pedido?->busines_id,
            'domiciliary_id' => $pedido?->domiciliary_id,
            'subject' => $datos['subject'],
            'description' => $datos['description'],
        ];

        try {
            $pqrs = DB::transaction(function () use ($radicacion, $fotos, $usuario, $caso, $request) {
                $pqrs = $radicacion->radicar($usuario, $caso);
                $fotos->guardar(FotosDeCasos::DE_LA_APP, (int) $pqrs->getKey(), array_values($request->file('photos') ?? []), (int) $usuario->getKey());

                return $pqrs;
            });
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Recibimos tu mensaje. Te respondemos al correo de tu cuenta.',
            'code' => $pqrs->code,
        ], 201);
    }

    /**
     * Lo que esta persona ya escribió, para no repetir el reclamo.
     *
     * Sin esta lista, quien no recibe respuesta en el mismo día vuelve a
     * radicar lo mismo, y el equipo acaba con tres casos del mismo problema.
     */
    public function index(Request $request)
    {
        $casos = Pqrs::where('user_id', $request->user()->user_id)
            ->latest('created_at')
            ->limit(20)
            ->get(['code', 'type', 'subject', 'status', 'created_at', 'resolved_at', 'resolution']);

        return response()->json(['data' => $casos]);
    }
}
