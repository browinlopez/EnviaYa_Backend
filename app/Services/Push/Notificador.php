<?php

declare(strict_types=1);

namespace App\Services\Push;

use App\Jobs\EnviarLotePush;
use App\Models\DeviceToken;
use App\Models\Marketing\PushCampaign;
use App\Models\Product\Product;
use App\Services\Identidad\RolesDelUsuario;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * MANDA UNA CAMPAÑA A LOS TELÉFONOS
 *
 * Entre "resolver el segmento" y "entregar" hay una traducción que no es obvia:
 * el segmento son PERSONAS y la entrega son DISPOSITIVOS. Una persona puede
 * tener el teléfono y la tableta, y otra puede no tener la app instalada. Por
 * eso la pantalla acaba mostrando dos números distintos, y por eso "llegó a
 * 3.000 personas" es falso si solo 800 tienen sesión abierta.
 *
 * EL ENVÍO VA EN COLA, por lotes. Firebase HTTP v1 manda un mensaje por
 * petición, así que mil teléfonos son mil llamadas: hacerlo dentro de la
 * petición del panel es un tiempo de espera agotado garantizado, y encima
 * dejaría la campaña marcada como enviada a medias.
 */
class Notificador
{
    /**
     * Cuántos dispositivos por trabajo encolado.
     *
     * Ni uno por trabajo —serían miles de trabajos para una campaña— ni todos en
     * uno —un fallo al final perdería el lote entero al reintentar—. Cien es del
     * orden de un minuto de trabajo, que es lo que conviene que dure algo que se
     * puede reintentar completo.
     */
    public const POR_LOTE = 100;

    public function __construct(private TransportePush $transporte) {}

    // Lo que un lote ocupa el worker antes de ceder el turno a los avisos de pedidos.
    private const SEGUNDOS_POR_TURNO = 10;

    /**
     * @param  list<int>  $usuarios
     * @return int dispositivos a los que se va a intentar
     */
    public function encolar(PushCampaign $campana, array $usuarios): int
    {
        $total = 0;

        // Por tandas: PostgreSQL no admite más de 65.535 parámetros en una consulta.
        foreach (array_chunk($usuarios, 1000) as $tanda) {
            $tokens = DeviceToken::vivos()->whereIn('user_id', $tanda)->pluck('token')->all();
            $total += count($tokens);

            foreach (array_chunk($tokens, self::POR_LOTE) as $lote) {
                EnviarLotePush::dispatch($campana->id, $lote);
            }
        }

        return $total;
    }

    /**
     * @param  list<string>  $tokens
     * @return array{pendientes: list<string>, reintentar: list<string>}
     */
    public function enviarLote(PushCampaign $campana, array $tokens, bool $ultimoIntento = true): array
    {
        $datos = $this->datosDelEnlace($campana) + [
            'tipo' => EnvioDeCampana::TIPO_DE_AVISO,
            // Si un reintento repite uno que sí llegó, el teléfono lo reemplaza en vez de sumarlo.
            EntregaDelPush::ETIQUETA => 'campana-'.$campana->id,
        ];
        // Con el rol, tocar el aviso abre la campana del comprador o la del negocio.
        $roles = DB::table('device_tokens as t')->whereIn('t.token', $tokens)
            ->selectRaw('t.token, '.RolesDelUsuario::sqlDelRol('t.user_id').' as rol')->pluck('rol', 'token');

        $limite = microtime(true) + self::SEGUNDOS_POR_TURNO;
        $entregados = $muertos = $reintentar = $pendientes = [];
        $fallidos = 0;

        foreach (array_values($tokens) as $i => $token) {
            if (microtime(true) >= $limite) {
                $pendientes = array_slice(array_values($tokens), $i);
                break;
            }

            // Se marca antes de enviar: si el worker muere a medias, el reintento no lo repite.
            $marca = "push:{$campana->id}:".sha1($token);

            if (! Cache::add($marca, 1, now()->addDay())) {
                continue;
            }

            $r = $this->transporte->enviar(
                [$token], $campana->title, $campana->body, $datos + ['rol' => (string) ($roles[$token] ?? '')],
            )[$token];

            if ($r->ok) {
                $entregados[] = $token;
            } elseif ($r->reintentable && ! $ultimoIntento) {
                Cache::forget($marca);
                $reintentar[] = $token;
            } else {
                $fallidos++;
                if ($r->permanente) {
                    $muertos[$token] = $r->motivo;
                }
            }
        }

        $this->anotar($campana, $entregados, $fallidos, $muertos);

        return ['pendientes' => $pendientes, 'reintentar' => $reintentar];
    }

    /**
     * @param  list<string>  $entregados
     * @param  array<string, string|null>  $muertos
     */
    private function anotar(PushCampaign $campana, array $entregados, int $fallidos, array $muertos): void
    {
        if ($muertos !== []) {
            DeviceToken::whereIn('token', array_map('strval', array_keys($muertos)))->update([
                'failed_at' => now(),
                'fail_reason' => substr((string) reset($muertos), 0, 120),
            ]);
        }

        if ($entregados !== []) {
            DeviceToken::whereIn('token', $entregados)->update(['last_seen_at' => now()]);
        }

        // Suma en la base y no en PHP: varios lotes de la misma campaña corren a la vez.
        DB::table('push_campaigns')->where('id', $campana->id)->update([
            'delivered_count' => DB::raw('COALESCE(delivered_count, 0) + '.count($entregados)),
            'failed_count' => DB::raw('COALESCE(failed_count, 0) + '.$fallidos),
        ]);
    }

    // Misma convención que los banners: la app ya sabe interpretar este par.
    /** @return array<string, string> */
    public function datosDelEnlace(PushCampaign $campana): array
    {
        if (($campana->link_type ?? 'none') === 'none' || ! $campana->link_value) {
            return ['campaign_id' => (string) $campana->id];
        }

        $datos = [
            'campaign_id' => (string) $campana->id,
            'link_type' => (string) $campana->link_type,
            'link_value' => (string) $campana->link_value,
        ];

        // Varias tiendas venden el producto: la app busca por su nombre en el barrio.
        if ($campana->link_type === 'product') {
            $nombre = Product::whereKey((int) $campana->link_value)->value('name');
            if ($nombre) {
                $datos['producto'] = (string) $nombre;
            }
        }

        return $datos;
    }

    public function transporte(): TransportePush
    {
        return $this->transporte;
    }
}
