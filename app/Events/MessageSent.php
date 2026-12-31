<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Chat\Chat;
use App\Models\Chat\ChatParticipant;
use App\Models\Chat\Message;
use App\Services\NegocioDelUsuario;
use App\Support\AvisoDelSistema;
use App\Support\CitaDelMensaje;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MessageSent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $message;

    /** Participantes del chat menos el autor. */
    public $destinatarios = [];

    /** La tienda dueña del chat, o null si no es chat de una tienda. */
    public ?int $negocioId = null;

    public function __construct(Message $message)
    {
        /*
         * Se relee de la base antes de emitir.
         *
         * `Message` tiene `$timestamps = false` y `created_at` no está en
         * `$fillable`: lo pone la base al insertar, así que el modelo recién
         * creado no lo conoce y el evento salía con `created_at: null`. La app
         * lo necesita para la hora del mensaje y para agrupar por día; sin él
         * mostraba "Invalid Date".
         */
        $this->message = $message->fresh() ?? $message;
        $this->message->load(['user', 'citado.user']);

        // Se resuelve acá y no en `broadcastOn()` porque ese método puede
        // llamarse más de una vez y esto es una consulta a la base.
        $this->destinatarios = ChatParticipant::where('chat_id', $this->message->chat_id)
            ->where('user_id', '!=', $this->message->user_id)
            ->pluck('user_id')
            ->all();

        $this->negocioId = self::tiendaDelChat((int) $this->message->chat_id);
    }

    // Solo si el chat lleva tienda y uno de sus participantes es dueño activo de ella: así no se cuela lo personal.
    public static function tiendaDelChat(int $chatId): ?int
    {
        $negocio = Chat::whereKey($chatId)->value('business_id');
        if ($negocio === null) {
            return null;
        }

        $negocios = app(NegocioDelUsuario::class);
        foreach (ChatParticipant::where('chat_id', $chatId)->pluck('user_id') as $userId) {
            if ($negocios->administra((int) $userId, (int) $negocio)) {
                return (int) $negocio;
            }
        }

        return null;
    }

    /*
     * Dos destinos: la conversación abierta y la bandeja de quien no la tiene
     * abierta.
     *
     * El canal del chat solo lo escucha quien está DENTRO de esa conversación.
     * La pantalla de Mensajes, que es la lista de todas, no puede escucharlo:
     * tendría que suscribirse a un canal por chat y aun así se perdería el
     * primer mensaje de un cliente nuevo —ese chat todavía no está en la lista,
     * así que no hay canal al que suscribirse—. Por eso el mensaje viaja
     * también al canal personal de cada participante.
     *
     * Se excluye al autor: ya tiene el mensaje en pantalla, y recibirlo de
     * vuelta le subiría el contador de no leídos de su propio mensaje.
     */
    public function broadcastOn(): array
    {
        $canales = [new PrivateChannel('chat.'.$this->message->chat_id)];

        foreach ($this->destinatarios as $userId) {
            $canales[] = new PrivateChannel('App.Models.User.'.$userId);
        }

        // El panel de la tienda (dueño y administradoras) oye su chat sin abrir el canal personal del dueño.
        if ($this->negocioId !== null) {
            $canales[] = new PrivateChannel('negocio.'.$this->negocioId.'.panel');
        }

        return $canales;
    }

    /*
     * Un nombre corto y estable para escuchar desde la app.
     *
     * Sin `broadcastAs`, Laravel emite el evento con el nombre completo de la
     * clase (`App\Events\MessageSent`), que ata el cliente a la ruta interna
     * del backend: mover o renombrar la clase rompería la escucha en teléfonos
     * ya instalados. El resto de eventos del proyecto ya lo hacen así.
     */
    public function broadcastAs(): string
    {
        return 'message.sent';
    }

    public function broadcastWith()
    {
        return [
            'message_id' => $this->message->message_id,
            // El chat y la fecha los necesita la app para colocar el mensaje:
            // sin `created_at` no puede agrupar por día ni poner la hora, y
            // acababa mostrando "Invalid Date".
            'chat_id' => $this->message->chat_id,
            // Para que el panel sepa de qué tienda es el mensaje que oye en su canal.
            'business_id' => $this->negocioId,
            'user_id' => $this->message->user_id,
            'role_id' => $this->message->role_id,
            'name' => $this->message->user->name ?? null,
            'content' => $this->message->content,
            // Quien lo escribió ya lo tiene en pantalla: con la clave lo reconoce y no lo pinta dos veces.
            'client_key' => $this->message->client_key,
            'respuesta_a' => CitaDelMensaje::de($this->message),
            /*
             * Sin `toDateTimeString()`: el modelo tiene `$timestamps = false` y
             * no castea `created_at`, así que al releerlo de la base llega como
             * texto y llamar al método de Carbon reventaba el evento entero
             * —el mensaje se guardaba y no se anunciaba—. Se manda tal cual, que
             * es el mismo formato que ya devuelve el listado de mensajes.
             */
            'created_at' => (string) $this->message->created_at,
            // Igual que el listado: el aviso automático llega marcado aunque lo firme la tienda.
            'sistema' => AvisoDelSistema::es((string) $this->message->content),
            // Un solo envío llega a los dos: la tienda pinta este texto, el cliente `content`.
            'para_la_tienda' => AvisoDelSistema::paraLaTienda((string) $this->message->content, (int) $this->message->chat_id),
        ];
    }
}
