<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CampanaPushRequest;
use App\Http\Requests\Admin\CorregirCampanaEnviadaRequest;
use App\Http\Requests\Admin\VistaPreviaDePushRequest;
use App\Models\DeviceToken;
use App\Models\Marketing\AdCampaign;
use App\Models\Marketing\Advertiser;
use App\Models\Marketing\Banner;
use App\Models\Marketing\Coupon;
use App\Models\Marketing\FeaturedBusiness;
use App\Models\Marketing\PushCampaign;
use App\Models\Order\DescuentoDeLaVenta;
use App\Queries\DestinatariosDePush;
use App\Services\Push\CampanaYaEnviada;
use App\Services\Push\EnvioDeCampana;
use App\Services\Push\Notificador;
use App\Support\FiltroDeFechas;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MarketingApiController extends Controller
{
    /**
     * KPIs del módulo. `range` en días, como el resto del panel.
     */
    public function overview(Request $request)
    {
        // Rango a medida (from/to del calendario) o ventana de `range` días.
        $from = $request->query('from');
        $to = $request->query('to');
        if ($from && $to) {
            $desde = CarbonImmutable::parse($from)->toDateString();
            $hasta = CarbonImmutable::parse($to)->toDateString();
            $dias = CarbonImmutable::parse($desde)->diffInDays($hasta) + 1;
        } else {
            $dias = max(1, min(365, (int) $request->query('range', 30)));
            $desde = now()->subDays($dias)->toDateString();
            $hasta = now()->toDateString();
        }

        $eventos = DB::table('banner_events')
            ->where('event_date', '>=', $desde)
            ->where('event_date', '<=', $hasta)
            ->selectRaw("SUM(CASE WHEN type = 'impression' THEN 1 ELSE 0 END) as impresiones")
            ->selectRaw("SUM(CASE WHEN type = 'click' THEN 1 ELSE 0 END) as clics")
            ->first();

        $impresiones = (int) ($eventos->impresiones ?? 0);
        $clics = (int) ($eventos->clics ?? 0);

        /*
         * Ingreso comprometido, no facturado: suma lo pactado en las campañas
         * y los destaques vigentes. Se nombra así a propósito para que nadie
         * lo confunda con caja: que una campaña esté activa no significa que
         * el anunciante ya haya pagado.
         */
        $comprometido = (float) AdCampaign::where('status', AdCampaign::ACTIVA)->sum('budget')
            + (float) FeaturedBusiness::vigente()->sum('paid_amount');

        // Los canjes son los descuentos con cupón de las ventas que cuentan como uso (ADR-009).
        $canjesBase = FiltroDeFechas::desde(
            DescuentoDeLaVenta::soloLasQueCuentan(
                DB::table('sale_discounts as d')->join('sales as s', 's.id', '=', 'd.sale_id')->where('d.type', 'coupon')
            ),
            'd.created_at',
            $desde,
        );
        $canjes = FiltroDeFechas::hasta($canjesBase, 'd.created_at', $hasta)
            ->selectRaw('COUNT(*) as total, COALESCE(SUM(d.amount), 0) as descontado')
            ->first();

        return response()->json([
            'range' => $dias,
            'totals' => [
                'advertisers' => Advertiser::where('status', 1)->count(),
                'campaigns_active' => AdCampaign::where('status', AdCampaign::ACTIVA)->count(),
                'banners_live' => Banner::entregable()->count(),
                'impressions' => $impresiones,
                'clicks' => $clics,
                'ctr' => $impresiones > 0 ? round($clics / $impresiones * 100, 2) : 0,
                'committed_revenue' => round($comprometido, 2),
                'coupons_active' => Coupon::vigente()->count(),
                'redemptions' => (int) ($canjes->total ?? 0),
                'discount_given' => round((float) ($canjes->descontado ?? 0), 2),
                'featured_live' => FeaturedBusiness::vigente()->count(),
            ],
            // Serie diaria para la gráfica. Se rellenan los días sin eventos:
            // una serie con huecos dibuja una línea que salta y miente sobre
            // la tendencia.
            'series' => $this->serieDiaria($desde, $hasta),
            'top_banners' => $this->mejoresBanners(5),
        ]);
    }

    private function serieDiaria(string $desde, string $hasta): array
    {
        $filas = DB::table('banner_events')
            ->where('event_date', '>=', $desde)
            ->where('event_date', '<=', $hasta)
            ->groupBy('event_date')
            ->orderBy('event_date')
            ->get([
                DB::raw('event_date::text as day'),
                DB::raw("SUM(CASE WHEN type = 'impression' THEN 1 ELSE 0 END) as impressions"),
                DB::raw("SUM(CASE WHEN type = 'click' THEN 1 ELSE 0 END) as clicks"),
            ])
            ->keyBy(fn ($f) => (string) $f->day);

        $serie = [];
        $cursor = CarbonImmutable::parse($desde);
        $fin = CarbonImmutable::parse($hasta);

        while ($cursor <= $fin) {
            $clave = $cursor->toDateString();
            $fila = $filas[$clave] ?? null;

            $serie[] = [
                'day' => $clave,
                'impressions' => (int) ($fila->impressions ?? 0),
                'clicks' => (int) ($fila->clicks ?? 0),
            ];

            $cursor = $cursor->addDay();
        }

        return $serie;
    }

    private function mejoresBanners(int $limite): array
    {
        return Banner::with('campaign.advertiser')
            ->orderByDesc('impressions_count')
            ->limit($limite)
            ->get()
            ->map(fn (Banner $b) => [
                'id' => $b->id,
                'title' => $b->title,
                'advertiser' => $b->campaign?->advertiser?->name,
                'impressions' => $b->impressions_count,
                'clicks' => $b->clicks_count,
                'ctr' => $b->impressions_count > 0
                    ? round($b->clicks_count / $b->impressions_count * 100, 2)
                    : 0,
            ])
            ->all();
    }

    /* ==================================================================
       ANUNCIANTES
       ================================================================== */

    public function pushCampaigns(Notificador $notificador)
    {
        $transporte = $notificador->transporte();

        return response()->json([
            'data' => PushCampaign::orderByDesc('id')->limit(200)->get(),
            /*
             * Estado del transporte, para que la pantalla pueda avisar ANTES de
             * que alguien arme una campaña entera. Sin credenciales de Firebase
             * el módulo funciona —se redactan, se segmentan, se cierran— y no
             * entrega nada: decirlo al final, cuando ya se envió, es tarde.
             */
            'transport' => [
                'name' => $transporte->nombre(),
                'ready' => $transporte->configurado(),
            ],
            // Cuántos teléfonos hay registrados en total. Es el techo de
            // cualquier campaña y casi nadie lo tiene presente.
            'devices' => DeviceToken::vivos()->count(),
        ]);
    }

    /**
     * Cuánta gente alcanzaría un segmento, antes de enviar nada.
     *
     * Existe porque un envío masivo no se puede deshacer: ver "4.812
     * destinatarios" antes de pulsar es la única oportunidad de notar que el
     * filtro estaba mal puesto.
     */
    public function pushPreview(VistaPreviaDePushRequest $request)
    {
        /* `['segment'] ?? []` y no `validated()` a secas: la consulta de abajo
           espera el CONTENIDO del segmento, no el sobre que lo envuelve. */
        $segmento = $request->validated()['segment'] ?? [];

        $usuarios = DestinatariosDePush::consulta($segmento)->select('u.id');

        return response()->json([
            'recipients' => (clone $usuarios)->count(),
            /*
             * Y a cuántos TELÉFONOS llegaría de verdad. Es el número que importa
             * y el que nadie espera: de 3.000 destinatarios pueden salir 800
             * envíos si el resto no tiene la app instalada con sesión abierta.
             * Verlo antes de pulsar es la diferencia entre calcular el alcance y
             * suponerlo.
             */
            'devices' => DeviceToken::vivos()->whereIn('user_id', $usuarios)->count(),
        ]);
    }

    public function storePushCampaign(CampanaPushRequest $request)
    {
        $datos = $request->validated();
        $datos['created_by'] = $request->user()?->user_id;

        $p = PushCampaign::create($datos);

        return response()->json(['message' => 'Notificación creada.', 'id' => $p->id], 201);
    }

    public function updatePushCampaign(Request $request, $id, CampanaYaEnviada $enviada)
    {
        $p = PushCampaign::findOr($id, fn () => abort(404, 'La notificación no existe.'));

        if ($p->sent_at !== null) {
            return $this->corregirLaEnviada($request, $p, $enviada);
        }

        if (! $p->editable()) {
            return response()->json([
                'message' => 'Esta notificación ya se envió y no se puede modificar.',
            ], 422);
        }

        /*
         * EN LINEA Y NO EN UN FormRequest, a proposito: la busqueda de arriba
         * contesta 404 cuando el registro no existe, y eso tiene que ir ANTES
         * que un error de validacion. Las reglas no se repiten: se piden a
         * `CampanaPushRequest` en modo parcial.
         */
        $p->update($request->validate(CampanaPushRequest::reglas(parcial: true)));

        return response()->json(['message' => 'Notificación actualizada.']);
    }

    // Enviada: solo título y texto; el segmento, la hora y el alcance quedan como salieron.
    private function corregirLaEnviada(Request $request, PushCampaign $p, CampanaYaEnviada $enviada)
    {
        if ($p->withdrawn_at !== null) {
            return response()->json(['message' => 'Esta notificación ya se retiró de la app.'], 422);
        }

        // Se pide aquí y no en la firma: la misma ruta recibe también las que no han salido.
        $datos = app(CorregirCampanaEnviadaRequest::class)->validated();

        $avisos = $enviada->corregir($p, trim($datos['title']), trim($datos['body']), $request->user()?->user_id);

        return response()->json([
            'message' => 'Notificación corregida en los avisos de la app. Lo que ya llegó al teléfono no cambia.',
            'corrected' => $avisos,
            'data' => $p->fresh(),
        ]);
    }

    // Saca la enviada de la campana de la app; la campaña y sus avisos quedan guardados.
    public function withdrawPushCampaign(Request $request, $id, CampanaYaEnviada $enviada)
    {
        $p = PushCampaign::findOr($id, fn () => abort(404, 'La notificación no existe.'));

        if ($p->sent_at === null) {
            return response()->json(['message' => 'Aún no se ha enviado: cancélala en vez de retirarla.'], 422);
        }

        $avisos = $enviada->retirar($p, $request->user()?->user_id);

        return response()->json([
            'message' => 'Retirada de la app. Lo que ya llegó al teléfono no se puede quitar.',
            'withdrawn' => $avisos,
            'data' => $p->fresh(),
        ]);
    }

    /**
     * Envía la campaña y congela su alcance.
     *
     * Resuelve el segmento —que son PERSONAS—, lo traduce a los DISPOSITIVOS
     * registrados de esas personas y encola el envío por lotes. Los dos números
     * son distintos y los dos importan: "llegó a 3.000 personas" es falso si
     * solo 800 tienen la app instalada con sesión abierta.
     *
     * El envío no ocurre en esta petición. Firebase manda un mensaje por
     * llamada, así que mil teléfonos son mil peticiones HTTP: hacerlas acá sería
     * un tiempo de espera agotado con la campaña marcada como enviada a medias.
     * La respuesta dice cuántos dispositivos se encolaron; lo entregado se ve
     * después, en la propia pantalla.
     */
    public function sendPushCampaign($id, Notificador $notificador, EnvioDeCampana $envio)
    {
        $p = PushCampaign::findOr($id, fn () => abort(404, 'La notificación no existe.'));

        if ($p->sent_at !== null) {
            return response()->json(['message' => 'Esta notificación ya se envió.'], 422);
        }

        if ($p->state === PushCampaign::CANCELADA) {
            return response()->json(['message' => 'Esta notificación está cancelada.'], 422);
        }

        $enviada = $envio->enviar((int) $p->id);

        if ($enviada === null) {
            return response()->json(['message' => 'Esta notificación ya se envió.'], 422);
        }

        ['recipients' => $destinatarios, 'devices' => $dispositivos] = $enviada;

        $transporte = $notificador->transporte();

        return response()->json([
            'message' => $dispositivos === 0
                ? "Ninguno de los {$destinatarios} destinatarios tiene un dispositivo registrado."
                : "En camino a {$dispositivos} dispositivo(s) de {$destinatarios} destinatario(s).",
            'recipients' => $destinatarios,
            'devices' => $dispositivos,
            // Se dice explícitamente para que el panel no afirme algo falso.
            'delivered' => $transporte->configurado(),
            'transport' => $transporte->nombre(),
            'note' => $transporte->configurado()
                ? null
                : 'No hay transporte de push configurado en el servidor: no se entregará nada. Falta FCM_CREDENTIALS.',
        ]);
    }

    public function cancelPushCampaign($id)
    {
        $p = PushCampaign::findOr($id, fn () => abort(404, 'La notificación no existe.'));

        if ($p->sent_at !== null) {
            return response()->json(['message' => 'No se puede cancelar: ya se envió.'], 422);
        }

        // Condicionada: la programada pudo salir entre la lectura de arriba y este cambio.
        $cancelada = PushCampaign::whereKey($p->id)->whereNull('sent_at')->update(['status' => PushCampaign::CANCELADA]);

        return $cancelada === 0
            ? response()->json(['message' => 'No se puede cancelar: ya se envió.'], 422)
            : response()->json(['message' => 'Notificación cancelada.']);
    }
}
