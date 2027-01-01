<?php

declare(strict_types=1);

namespace App\Http\Controllers\Chat;

use App\Events\MessageSent;
use App\Exceptions\PesoDeLaPreorden;
use App\Exceptions\ProductoAgotado;
use App\Http\Controllers\Concerns\ComprobarPertenencia;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chat\ChatsDeUnaPersonaRequest;
use App\Http\Requests\Chat\MandarMensajeRequest;
use App\Http\Requests\Chat\MarcarMensajeRequest;
use App\Http\Requests\Chat\MensajesDelChatRequest;
use App\Http\Resources\Chat\ChatDeLaListaResource;
use App\Http\Resources\Chat\ChatResource;
use App\Http\Resources\Chat\MensajeDelChatResource;
use App\Http\Resources\Chat\MensajeResource;
use App\Models\Business;
use App\Models\Chat\Chat;
use App\Models\Chat\ChatParticipant;
use App\Models\Chat\Message;
use App\Models\Chat\Preorden;
use App\Models\User;
use App\Services\AnuncioDeMensaje;
use App\Services\Avisos;
use App\Services\NegocioDelUsuario;
use App\Services\PesajeDeLaPreorden;
use App\Services\PreordenDelChat;
use App\Services\RecibosDelChat;
use App\Support\AvisoDelSistema;
use App\Support\PaginaOpcional;
use App\Support\TiendaCerrada;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ChatController extends Controller
{
    use ComprobarPertenencia;

    public function __construct(private readonly RecibosDelChat $recibos) {}

    public function sendMessage(MandarMensajeRequest $request)
    {
        // Escribir EN NOMBRE DE OTRO: `user_id` venia del cuerpo, asi que
        // se podian mandar mensajes haciendose pasar por cualquiera.
        if ($no = $this->negarCuentaAjena($request, $request->user_id)) {
            return $no;
        }

        $hecho = DB::transaction(function () use ($request) {
            // Obtener usuarios
            $sender = User::findOrFail($request->user_id);
            $recipient = User::findOrFail($request->recipient_id);

            /*
             * DOS MENSAJES A LA VEZ CREABAN DOS CHATS.
             *
             * Buscar y crear no son atómicos: dos envíos casi simultáneos
             * —«Buenos días» dos veces, un toque doble— no encontraban el chat
             * y lo creaban cada uno. En producción quedaron dos conversaciones
             * con la misma persona, a un segundo de diferencia, y el mensaje
             * partido entre las dos.
             *
             * Bloquear las filas de ambos usuarios pone en fila a quien llegue
             * segundo: espera a que el primero confirme y ya encuentra el chat.
             * Se bloquean en el mismo orden siempre para no cruzarse.
             */
            User::whereIn('id', collect([$sender->user_id, $recipient->user_id])->sort()->values())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // Con las filas bloqueadas, el reintento ya ve el mensaje que alcanzó a guardarse.
            $clave = $request->filled('client_key') ? strtolower((string) $request->input('client_key')) : null;
            if ($clave !== null && ($previo = $this->yaEnviado($sender, $clave)) !== null) {
                return $previo;
            }

            /*
             * DE QUE MOSTRADOR ES, Y POR QUE ENTRA EN LA BUSQUEDA.
             *
             * Antes el chat se buscaba solo por la pareja de personas. Si el
             * mismo vecino le escribia a los DOS locales del mismo dueno, los
             * dos hilos se fundian en UNO: la pregunta del medicamento y la
             * del almuerzo mezcladas por fecha, sin forma de separarlas.
             *
             * Con el negocio en la busqueda son dos conversaciones, cada una
             * en su local. Y un chat SIN negocio --un domiciliario, soporte--
             * sigue siendo el suyo y no se mezcla con los de mostrador.
             */
            $negocioId = $this->negocioDeLaConversacion($request, $sender, $recipient);

            // Una preorden solo la arma el cliente o quien administra ese negocio.
            $tarjeta = PreordenDelChat::tarjeta((string) $request->content);
            if ($tarjeta !== null && ! app(PreordenDelChat::class)->puedeMandar($sender, $negocioId, $tarjeta)) {
                return response()->json(['message' => 'No puedes mandar ese pedido en esta conversación.'], 403);
            }

            $contenido = (string) $request->content;
            if ($tarjeta !== null && $negocioId !== null) {
                $completa = app(PreordenDelChat::class)->conComoSePidio((int) $negocioId, $tarjeta);
                if (is_string($completa)) {
                    return response()->json(['message' => $completa, 'reason' => 'peso_sin_cantidad'], 422);
                }
                try {
                    $completa = app(PesajeDeLaPreorden::class)->tarjetaNueva((int) $negocioId, $completa,
                        PreordenDelChat::deQuien($completa) === 'negocio');
                } catch (PesoDeLaPreorden $e) {
                    return response()->json(['message' => $e->getMessage(), 'reason' => $e->motivo], 422);
                }
                // Solo se reescribe si cambió: la tarjeta de la app llega tal cual la mandó.
                if ($completa !== $tarjeta) {
                    $tarjeta = $completa;
                    $contenido = (string) json_encode($completa);
                }
            }

            if ($tarjeta !== null && $negocioId !== null
                && ($agotado = app(PreordenDelChat::class)->agotadoAlMandar((int) $negocioId, $tarjeta)) !== null) {
                return response()->json(['message' => $agotado, 'reason' => 'agotado'], 422);
            }

            // La del cliente es su pedido al tendero; la del tendero sí puede ir cerrada y se paga al abrir.
            $tienda = $tarjeta !== null && $negocioId !== null && PreordenDelChat::deQuien($tarjeta) === 'cliente'
                ? Business::find($negocioId) : null;
            if ($tienda !== null && ($cerrada = TiendaCerrada::rechazo($tienda))) {
                return $cerrada;
            }

            $chat = Chat::where('type', 'private')
                ->where(fn ($q) => $negocioId === null
                    ? $q->whereNull('business_id')
                    : $q->where('business_id', $negocioId))
                ->whereHas('participants', fn ($q) => $q->where('user_id', $sender->user_id))
                ->whereHas('participants', fn ($q) => $q->where('user_id', $recipient->user_id))
                ->first();

            // La app instalada no manda clave: la misma preorden se reconoce por su número.
            if ($tarjeta !== null && $chat !== null && ($previo = $this->preordenYaEnviada($chat, $sender, $tarjeta)) !== null) {
                return $previo;
            }

            $citado = $request->filled('reply_to_message_id') ? (int) $request->input('reply_to_message_id') : null;
            if ($citado !== null && ($chat === null || ! Message::whereKey($citado)->where('chat_id', $chat->chat_id)->exists())) {
                return response()->json(['message' => 'El mensaje al que respondes no es de esta conversación.'], 422);
            }

            // Si no existe, crear el chat
            if (! $chat) {
                $chat = Chat::create([
                    'type' => 'private', // siempre privado para chats 1 a 1
                    'busines_id' => $negocioId,
                ]);

                // Uno por uno y no `insert`: el modelo traduce el rol de la app al catálogo V3.
                foreach ([$sender, $recipient] as $quien) {
                    ChatParticipant::create([
                        'chat_id' => $chat->chat_id,
                        'user_id' => $quien->user_id,
                        'role_id' => $quien->rol,
                        'joined_at' => now(),
                    ]);
                }
            }
            $message = Message::create([
                'chat_id' => $chat->chat_id,
                'user_id' => $sender->user_id,
                'role_id' => $sender->rol,
                'content' => $contenido,
                'created_at' => now(),
                'client_key' => $clave,
                'reply_to_message_id' => $citado,
            ]);

            if ($tarjeta !== null) {
                app(PreordenDelChat::class)->registrar($message);
            }

            return [$message, $chat, $sender, (int) $recipient->user_id];
        });

        if ($hecho instanceof JsonResponse) {
            return $hecho;
        }
        if ($hecho instanceof Message) {
            return $this->enviado($hecho);
        }

        // Ya guardado y sin bloqueos: un aviso lento no hace esperar a los demás mensajes.
        [$message, $chat, $sender, $destinatario] = $hecho;
        $this->recibos->leido((int) $chat->chat_id, (int) $sender->user_id);
        app(AnuncioDeMensaje::class)->anunciar($message, $chat, $sender, $destinatario);

        return $this->enviado($message);
    }

    private function enviado(Message $message): JsonResponse
    {
        $mensaje = (new MensajeDelChatResource($message->load(['user', 'citado.user'])))->resolve();

        return response()->json([
            'message' => 'Mensaje enviado',
            'chat_id' => $message->chat_id,
            // `data` es lo que lee la app instalada; `mensaje` trae la misma forma que el listado.
            'data' => $message->unsetRelation('citado'),
            'mensaje' => $mensaje,
        ], 201);
    }

    private function yaEnviado(User $sender, string $clave): ?Message
    {
        return Message::where('user_id', $sender->user_id)->where('client_key', $clave)->first();
    }

    /** @param  array<string, mixed>  $tarjeta */
    private function preordenYaEnviada(Chat $chat, User $sender, array $tarjeta): ?Message
    {
        $numero = $tarjeta['preorder_id'] ?? null;
        if (! is_scalar($numero) || (string) $numero === '') {
            return null;
        }

        return Message::where('chat_id', $chat->chat_id)->where('user_id', $sender->user_id)
            ->where('created_at', '>=', now()->subDay())->orderByDesc('id')->get()
            ->first(fn (Message $m) => (string) (PreordenDelChat::tarjeta($m->content)['preorder_id'] ?? '') === (string) $numero);
    }

    public function getMessages(MensajesDelChatRequest $request)
    {
        // si viene chat_id se comporta igual que antes
        // Las dos formas de pedirla las valida `MensajesDelChatRequest`.
        // Con cursor, los mensajes van aparte y por tandas: no se carga la conversación entera.
        $relaciones = PaginaOpcional::pide($request)
            ? ['participants.user'] : ['messages.user', 'messages.citado.user', 'participants.user'];

        if ($request->filled('chat_id')) {
            $chat = Chat::with($relaciones)->find($request->chat_id);

            /*
             * SOLO QUIEN ESTA EN LA CONVERSACION.
             *
             * `chat_id` llegaba en el cuerpo y no se comparaba con nadie:
             * con cualquier cuenta se leia lo que se escribieron un
             * comprador, un tendero y un domiciliario. Los identificadores
             * son correlativos, asi que recorrerlos no requiere ingenio.
             */
            if ($chat && ! $this->participaEnElChat($request, $chat)) {
                return response()->json(['message' => 'Esa conversacion no es tuya.'], 403);
            }

            if (! $chat) {
                return response()->json([
                    'chat_id' => $request->chat_id,
                    'messages' => [],
                    'participants' => [],
                ]);
            }

            // Abrirla es leerla: sus mensajes dejan de contar como nuevos.
            $this->marcarLeido($chat, (int) $request->user()?->user_id);

            return $this->formatChatResponse($chat, $request);
        }

        // Sin chat_id, la pareja: ya validada por `MensajesDelChatRequest`.
        $userId = $request->input('user_id');
        $recipientId = $request->input('recipient_id');

        // Con la pareja en el cuerpo, cualquiera leía la conversación de dos desconocidos.
        if ($no = $this->negarCuentaAjena($request, $userId)) {
            return $no;
        }

        // buscar chat privado existente entre esos dos usuarios
        $chat = Chat::where('type', 'private')
            ->whereHas('participants', function ($q) use ($userId) {
                $q->where('user_id', $userId);
            })
            ->whereHas('participants', function ($q) use ($recipientId) {
                $q->where('user_id', $recipientId);
            })
            ->with($relaciones)
            ->first();

        if (! $chat) {
            // no hay chat creado todavía, devolver vacío
            return response()->json([
                'chat_id' => null,
                'messages' => [],
                'participants' => [],
            ]);
        }

        $this->marcarLeido($chat, (int) $request->user()?->user_id);

        return $this->formatChatResponse($chat, $request);
    }

    public function updateMessage(MarcarMensajeRequest $request)
    {

        $message = Message::findOrFail($request->message_id);

        /*
         * Editar el mensaje de otro: solo su autor... SALVO para contestar una
         * pre-orden.
         *
         * La pre-orden la escribe el tendero y la confirma o la cancela el
         * cliente, y eso se guarda cambiando el `status` de la tarjeta. Con la
         * regla de «solo el autor» el cliente recibía un 403 que la app se
         * tragaba: los productos sí pasaban al carrito, pero la tarjeta se
         * quedaba «pendiente» para siempre en los dos teléfonos.
         *
         * Se permite lo justo: la otra persona del chat cambia el ESTADO de
         * una tarjeta de pre-orden a confirmada o cancelada. Los productos,
         * las cantidades y los precios tienen que llegar idénticos; si cambia
         * cualquier otra cosa, vuelve a mandar la regla del autor.
         */
        if (PreordenDelChat::tarjeta((string) $message->content) !== null) {
            return $this->responderPreorden($request, $message);
        }

        if ($no = $this->negarCuentaAjena($request, $message->user_id)) {
            return $no;
        }

        $contenido = (string) json_encode($request->content);

        // Una preorden solo entra por `sendMessage`, que mira quién la arma y la deja pendiente.
        if (PreordenDelChat::tarjeta($contenido) !== null) {
            return response()->json(['message' => 'Un mensaje no se puede convertir en pedido.'], 403);
        }

        $message->content = $contenido;
        $message->save();

        return response()->json([
            'success' => true,
            'message' => (new MensajeResource($message))->resolve(),
        ]);
    }

    private function responderPreorden(Request $request, Message $message)
    {
        $yo = (int) $request->user()?->user_id;

        try {
            $resultado = $this->contestarPreorden($message, $yo, $request);
        } catch (ProductoAgotado $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => 'agotado'], 422);
        } catch (PesoDeLaPreorden $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->motivo], 422);
        }

        [$message, $nueva, $resumen] = $resultado;

        // Con la tienda cerrada el cambio del cliente se frena como su pedido: con la hora en que abre.
        if ($nueva === TiendaCerrada::MOTIVO && ($tienda = Business::find($message->chat?->busines_id))) {
            return TiendaCerrada::rechazo($tienda);
        }

        if (is_string($nueva)) {
            $codigo = match ($nueva) {
                'cerrada', 'preorden_pagada', 'cobro_en_curso', 'ya_pagada', 'pagando' => 409,
                'ajena', 'no_permitido' => 403,
                default => 422,
            };

            // El reemplazo dice por qué no: el tendero puede escoger otro producto en vez de adivinar.
            $porQue = [
                'reemplazo_invalido' => 'Solo puedes reemplazar un producto que quitas, y una vez.',
                'reemplazo_no_disponible' => 'Ese producto no está a la venta en tu tienda o no tiene precio.',
                'reemplazo_otra_unidad' => 'El reemplazo debe venderse igual: por unidades, o al peso en la misma medida.',
                'preorden_pagada' => 'El cliente ya pagó este pedido: ya no se puede cambiar.',
                'cobro_en_curso' => 'El cliente está pagando este pedido. Espera a que termine o a que el pago venza.',
                'precio_invalido' => 'El precio por unidad debe ser de al menos $100.',
                'agregado_no_disponible' => 'Ese producto no está a la venta en tu tienda o no tiene precio.',
                'agregado_otro_precio' => 'Lo que agregas va con el precio de tu catálogo.',
                'agregado_repetido' => 'Ese producto ya está en el pedido: sube su cantidad.',
                'agregado_otra_unidad' => 'Ese producto no se vende así: revisa si va por cantidad o por valor.',
                'cantidad_invalida' => 'Revisa la cantidad.',
                'ya_pagada' => 'Ese pedido ya se pagó: ya no se puede cambiar.',
                'pagando' => 'Estás pagando este pedido. Espera a que termine o a que el pago venza.',
                'no_lo_vende' => 'La tienda ya no vende ese producto.',
                'no_se_pide_asi' => 'Ese producto no se pide así: revisa si va por libras o por valor.',
                'sin_cambios' => 'No cambiaste nada del pedido.',
                'sin_productos' => 'Deja al menos un producto. Si ya no lo quieres, toca «Ya no lo quiero».',
                'nota_larga' => 'La nota va corta: hasta 80 letras.',
            ];

            return response()->json([
                'message' => $porQue[$nueva] ?? ($codigo === 409 ? 'Ese pedido ya se contestó.' : 'No puedes cambiar ese pedido así.'),
                'reason' => $nueva,
            ], $codigo);
        }

        $this->anunciarRespuesta($message, $nueva, $yo, $resumen === null);

        if ($resumen !== null) {
            $this->anunciarResumen($resumen, $yo);
        }

        return response()->json([
            'success' => true,
            'message' => (new MensajeResource($message))->resolve(),
        ]);
    }

    /** @return array{0: Message, 1: array<string, mixed>|string, 2: Message|null} */
    private function contestarPreorden(Message $message, int $yo, Request $request): array
    {
        return DB::transaction(function () use ($message, $yo, $request) {
            $fresco = Message::whereKey($message->message_id)->lockForUpdate()->firstOrFail();
            $nueva = app(PreordenDelChat::class)->responder($fresco, $yo, (array) $request->input('content'));
            $resumen = null;
            if (is_array($nueva)) {
                $resumen = app(PreordenDelChat::class)->aplicar($fresco, $nueva, $yo);
                $fresco->refresh();
                $nueva = PreordenDelChat::tarjeta((string) $fresco->content) ?? $nueva;
            }

            return [$fresco, $nueva, $resumen];
        });
    }

    // El resumen del ajuste sale como cualquier mensaje del negocio: en vivo y con push.
    private function anunciarResumen(Message $resumen, int $yo): void
    {
        $chat = Chat::find($resumen->chat_id);
        $autor = User::find($yo);

        if ($chat === null || $autor === null) {
            return;
        }

        $this->recibos->leido((int) $chat->chat_id, $yo);
        $otros = ChatParticipant::where('chat_id', $chat->chat_id)->where('user_id', '!=', $yo)->pluck('user_id');
        foreach ($otros as $otro) {
            app(AnuncioDeMensaje::class)->anunciar($resumen, $chat, $autor, (int) $otro);
        }
    }

    /** @param  array<string, mixed>  $tarjeta */
    private function anunciarRespuesta(Message $message, array $tarjeta, int $yo, bool $conAviso = true): void
    {
        // Sin esto el otro teléfono solo veía el cambio al minuto, con el sondeo.
        try {
            broadcast(new MessageSent($message));
        } catch (\Throwable $e) {
            Log::warning('No se pudo anunciar la respuesta a la preorden', ['error' => $e->getMessage()]);
        }

        $chat = Chat::find($message->chat_id);
        $negocio = $chat?->busines_id ? (string) $chat->negocio()->value('name') : '';
        $actor = User::find($yo);
        $esDelNegocio = $negocio !== '' && (int) $actor?->rol === 2;
        $titulo = $esDelNegocio ? $negocio : (string) ($actor->name ?? 'VeciPa\'Ya');
        $total = '$'.number_format((float) ($tarjeta['total'] ?? PreordenDelChat::total($tarjeta['items'] ?? [])), 0, ',', '.');

        $texto = match (true) {
            $tarjeta['status'] === PreordenDelChat::CONFIRMADA && $esDelNegocio => "Confirmó tu pedido: {$total}. Ya puedes pagar.",
            $tarjeta['status'] === PreordenDelChat::CONFIRMADA => "Confirmó el pedido: {$total}.",
            $tarjeta['status'] === PreordenDelChat::PENDIENTE => "Cambió tu pedido: {$total}. Revísalo.",
            $esDelNegocio => 'No pudo atender tu pedido.',
            default => 'Canceló el pedido.',
        };

        // Con resumen del ajuste ya le llega su push: «Ya puedes pagar» encima diría lo contrario.
        $otros = $conAviso ? ChatParticipant::where('chat_id', $message->chat_id)->where('user_id', '!=', $yo)->pluck('user_id') : [];
        foreach ($otros as $otro) {
            Avisos::para((int) $otro, 'preorden_respondida', $texto, [
                'chat_id' => $message->chat_id,
                'message_id' => $message->message_id,
                'business_id' => $chat?->busines_id,
                'status' => $tarjeta['status'],
                'remitente_id' => $yo,
                'remitente_nombre' => $titulo,
                'remitente_rol' => (int) $actor?->rol,
            ], titulo: $titulo);
        }
    }

    /**
     * Arma el JSON de salida para un chat dado
     */
    protected function formatChatResponse(Chat $chat, ?Request $request = null)
    {
        if ($request === null || ! PaginaOpcional::pide($request)) {
            return response()->json(AvisoDelSistema::recordando(fn () => (new ChatResource($chat))->resolve()));
        }

        // Del más nuevo hacia atrás; cada tanda se entrega en el orden de siempre, del viejo al nuevo.
        $pagina = AvisoDelSistema::recordando(fn () => PaginaOpcional::porCursor($request,
            Message::where('chat_id', $chat->chat_id)->with(['user', 'citado.user'])->orderByDesc('id'),
            fn (Message $m) => (new MensajeDelChatResource($m))->resolve()));
        $pagina['data'] = array_reverse($pagina['data']);

        return response()->json(Arr::except((new ChatResource($chat->setRelation('messages', collect())))->resolve(), 'messages') + $pagina);
    }

    public function getUserChats(ChatsDeUnaPersonaRequest $request)
    {
        // Trae el último mensaje de cada chat: con un `user_id` ajeno se leía la lista de otro.
        if ($no = $this->negarCuentaAjena($request, $request->user_id)) {
            return $no;
        }

        // Se precarga el último mensaje de cada chat: sin él la lista solo
        // podía mostrar el nombre del contacto, sin vista previa ni fecha.
        /*
         * EL LOCAL QUE SE ESTA MIRANDO, SI LO DICEN.
         *
         * Se incluyen tambien los chats SIN negocio, y no es por timidez:
         * un chat sin negocio es soporte respondiendo un reclamo --que el
         * dueno tiene que ver mire el local que mire-- o una conversacion
         * vieja de cuando esto no se guardaba. Filtrar en seco los haria
         * desaparecer de los dos locales, que se lee como datos perdidos.
         */
        $negocioId = $request->filled('busines_id') ? (int) $request->busines_id : null;

        $consulta = Chat::whereHas('participants', function ($q) use ($request) {
            $q->where('user_id', $request->user_id);
        })
            ->when($negocioId, fn ($q) => $q->where(
                fn ($w) => $w->where('business_id', $negocioId)->orWhereNull('business_id'),
            ))
            ->with([
                'participants.user',
                'negocio:id,name',
                // La relación ordena por id: sin reorder() salía el primer mensaje del chat.
                'messages' => fn ($q) => $q->reorder()->latest('created_at')->orderByDesc('id')->limit(1),
            ]);

        $meta = null;
        if (PaginaOpcional::pide($request)) {
            // El mismo orden que abajo, pero en la base: así solo se arma la página pedida.
            $consulta->orderByRaw('(SELECT MAX(m.created_at) FROM messages m WHERE m.chat_id = chats.id) DESC NULLS LAST')
                ->orderByDesc('chats.id');
            $meta = PaginaOpcional::metaDePagina(PaginaOpcional::numero($request), PaginaOpcional::tamano($request),
                (clone $consulta)->toBase()->getCountForPagination());
            $chats = $consulta->forPage($meta['page'], $meta['per_page'])->get();
        } else {
            $chats = $consulta->get()
                // Los chats con actividad reciente van primero; los que no tienen
                // ningún mensaje quedan al final.
                ->sortByDesc(fn ($chat) => optional($chat->messages->first())->created_at)
                ->values();
        }

        /*
         * CUÁNTOS SIN LEER, por conversación y en UNA consulta: los mensajes
         * de los demás después del último que esta persona leyó.
         * La app ya pintaba `unread_count` y nunca llegaba.
         */
        $yo = (int) $request->user()->user_id;
        $sinLeer = $chats->isEmpty() ? collect() : DB::table('messages as m')
            ->join('chat_participants as p', function ($j) use ($yo) {
                $j->on('p.chat_id', '=', 'm.chat_id')->where('p.user_id', '=', $yo);
            })
            ->whereIn('m.chat_id', $chats->pluck('chat_id'))
            ->where('m.user_id', '!=', $yo)
            // Por número de mensaje y no por hora: ver la migración
            // `hasta_donde_leyo_cada_uno`.
            ->where(fn ($q) => $q->whereNull('p.last_read_message_id')
                ->orWhereColumn('m.id', '>', 'p.last_read_message_id'))
            ->groupBy('m.chat_id')
            ->selectRaw('m.chat_id, COUNT(*) as cuantos')
            ->pluck('cuantos', 'chat_id');

        // La preorden viva de cada chat, para resaltarla en la lista: la más nueva, en una consulta.
        $abiertas = $chats->isEmpty() ? collect() : Preorden::whereIn('chat_id', $chats->pluck('chat_id'))
            // La «pagada» con el QR sin cobrar sigue viva: espera el pago.
            ->where(fn ($q) => $q->where('status', 'pending')->orWhere(fn ($q) => $q->where('status', 'confirmed')
                ->whereExists(fn ($s) => $s->from('sales')->whereColumn('sales.id', 'preorders.sale_id')
                    ->where('sales.status', 'draft')->selectRaw('1'))))
            ->orderByDesc('id')
            ->get(['id', 'chat_id', 'message_id', 'origin', 'confirmed_at'])
            ->unique('chat_id')
            ->keyBy('chat_id');

        $formattedChats = AvisoDelSistema::recordando(fn () => $chats->map(
            fn ($chat) => (new ChatDeLaListaResource($chat))->resolve()
                + ['unread_count' => (int) ($sinLeer[$chat->chat_id] ?? 0)]
                + ['preorden_abierta' => self::preordenAbierta($abiertas->get($chat->chat_id))],
        ));

        $this->recibos->listaEntregada($chats->pluck('chat_id')->map(fn ($id) => (int) $id)->all(), $yo);

        return response()->json($meta === null ? $formattedChats : ['data' => $formattedChats->values()->all(), 'meta' => $meta]);
    }

    // Confirmada espera el pago; pendiente del cliente la confirma la tienda; de la tienda, el cliente.
    /** @return array{message_id: int|null, estado: string, confirmada_at: string|null}|null */
    private static function preordenAbierta(?Preorden $p): ?array
    {
        if ($p === null) {
            return null;
        }

        return [
            'message_id' => $p->message_id === null ? null : (int) $p->message_id,
            'estado' => match (true) {
                $p->confirmed_at !== null => 'espera_el_pago',
                $p->origin === 'cliente' => 'por_confirmar',
                default => 'espera_al_cliente',
            },
            'confirmada_at' => $p->confirmed_at?->toIso8601String(),
        ];
    }

    /**
     * De que negocio es esta conversacion, si es de alguno.
     *
     * TRES CAMINOS, Y EL ORDEN IMPORTA:
     *
     *  1. Lo que diga quien escribe. El panel sabe que local esta mirando
     *     y lo manda. Pero NO se acepta a ciegas: el negocio tiene que ser
     *     de uno de los dos que hablan, o cualquiera podria colgar su
     *     conversacion del mostrador de otro.
     *
     *  2. Deducirlo, cuando no hay duda: uno de los dos es dueno y tiene
     *     UN solo negocio. Esto es lo que hace que la app publicada
     *     --que no manda nada-- siga clasificando bien sin tocarla.
     *
     *  3. Nulo. Dos duenos, dos negocios, o ningun dueno: no se adivina.
     *     Mover una conversacion a un mostrador al azar es peor que
     *     dejarla sin mostrador.
     */
    private function negocioDeLaConversacion(Request $request, User $emisor, User $destino): ?int
    {
        $suyos = fn (User $u) => app(NegocioDelUsuario::class)->negociosDe((int) $u->getKey())
            ->pluck('id')
            ->map(fn ($x) => (int) $x)
            ->unique()
            ->values();

        $deLosDos = $suyos($emisor)->merge($suyos($destino))->unique()->values();

        if ($request->filled('busines_id')) {
            $pedido = (int) $request->busines_id;

            if ($deLosDos->contains($pedido)) {
                return $pedido;
            }

            /*
             * Un negocio que no es de ninguno de los dos se IGNORA, y se sigue
             * al paso siguiente en vez de devolver nulo.
             *
             * La diferencia importa: si una app vieja manda un negocio
             * caducado, devolver nulo dejaria la conversacion sin mostrador y
             * el dueno tendria que buscarla a mano. Ignorarlo y deducir pone
             * la conversacion donde le toca cuando el dueno tiene uno solo.
             */
        }

        return $deLosDos->count() === 1 ? (int) $deLosDos->first() : null;
    }

    // Hasta el último que se le entregó en esta lectura: uno que entre justo ahora sigue sin leer.
    private function marcarLeido(Chat $chat, int $userId): void
    {
        $quien = $this->recibos->participanteDe($chat, $userId);
        // Con cursor los mensajes no están cargados: el último se pregunta a la base.
        $ultimo = $chat->relationLoaded('messages')
            ? $chat->messages->max('message_id') : Message::where('chat_id', $chat->chat_id)->max('id');
        if ($quien !== null && $ultimo !== null) {
            $this->recibos->leido((int) $chat->chat_id, $quien, (int) $ultimo);
        }
    }

    /**
     * Si quien pregunta esta en la conversacion.
     *
     * El equipo interno tambien: soporte necesita poder leer un chat cuando
     * alguien reclama, y su propia puerta ya esta comprobada aparte.
     */
    private function participaEnElChat(Request $request, Chat $chat): bool
    {
        $user = $request->user();

        if (! $user) {
            return false;
        }

        if ((int) $user->rol === 4) {
            return true;
        }

        if ($chat->participants->contains(fn ($p) => (int) $p->user_id === (int) $user->user_id)) {
            return true;
        }

        // En un chat de mostrador, quien administra ese negocio también es el negocio.
        return $chat->busines_id !== null
            && $this->administraElNegocio($request, $chat->busines_id);
    }
}
