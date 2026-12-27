<?php

declare(strict_types=1);

namespace Tests\V3\Pagos;

use App\Models\User;
use App\Services\MediosDePago;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// La API del datáfono de mentira: nunca se llama a Bold; los avisos van con la llave de prueba.
final class Datafono
{
    public const LLAVE = 'llave-del-datafono-de-prueba';

    public const URL = 'https://integra.prueba';

    /** @var list<array<string, mixed>> */
    public const TERMINALES = [
        ['terminal_model' => 'N86', 'terminal_serial' => 'SERIAL-A', 'status' => 'BINDED', 'name' => 'Smart Pro A'],
        ['terminal_model' => 'N86', 'terminal_serial' => 'SERIAL-B', 'status' => 'BINDED', 'name' => 'Smart Pro B'],
        ['terminal_model' => 'N910', 'terminal_serial' => 'SERIAL-C', 'status' => 'BINDED', 'name' => 'Smart C'],
    ];

    /** @var list<array<string, mixed>> */
    public static array $enviados = [];

    // El código de error con que Bold contesta el cobro (AP004…), o null si lo recibe.
    public static ?string $error = null;

    /** @var array<string, list<array<string, mixed>>> */
    public static array $notificaciones = [];

    public static function falso(): void
    {
        self::$enviados = [];
        self::$error = null;
        self::$notificaciones = [];
        config([
            'services.bold.datafono_key' => self::LLAVE,
            'services.bold.integrations_url' => self::URL,
            'services.bold.datafono_email' => 'cuenta@vecipaya.test',
            'services.bold.webhook_secret' => Bold::SECRETO,
            'services.bold.entorno' => 'produccion',
            'services.rutas.proveedor' => 'osrm',
            'services.rutas.osrm_url' => 'https://osrm.test',
        ]);

        Http::fake(function (Request $r) {
            if (str_contains($r->url(), 'osrm.test')) {
                return Http::response(['routes' => [['geometry' => 'abc']]]);
            }

            if (! str_starts_with($r->url(), self::URL)) {
                return null;
            }

            $ruta = (string) parse_url($r->url(), PHP_URL_PATH);

            return match (true) {
                $ruta === '/payments/binded-terminals' => Http::response(['payload' => ['available_terminals' => self::TERMINALES], 'errors' => []]),
                $ruta === '/payments/app-checkout' => self::cobro($r),
                str_starts_with($ruta, '/payments/webhook/notifications/') => Http::response([
                    'notifications' => self::$notificaciones[rawurldecode(substr($ruta, strlen('/payments/webhook/notifications/')))] ?? [],
                ]),
                default => Http::response([], 404),
            };
        });
    }

    private static function cobro(Request $r): mixed
    {
        if (self::$error !== null) {
            return Http::response(['payload' => null, 'errors' => [['code' => self::$error, 'message' => 'No']]], 400);
        }

        self::$enviados[] = $r->data();

        return Http::response(['payload' => ['integration_id' => 'int-'.count(self::$enviados)], 'errors' => []], 201);
    }

    /** @return array<string, mixed> */
    public static function aviso(string $referencia, string $tipo = 'SALE_APPROVED', ?float $monto = null, ?string $idBold = null): array
    {
        $monto ??= (float) DB::table('payment_intents')->where('provider_reference', $referencia)->value('amount');

        return [
            'id' => 'evt-'.$referencia.'-'.$tipo.'-'.($idBold ?? 'uno'),
            'type' => $tipo,
            'subject' => $idBold ?? 'PAY-'.$referencia,
            'source' => '/payments',
            'data' => [
                'payment_id' => $idBold ?? 'PAY-'.$referencia,
                'amount' => ['currency' => 'COP', 'total' => $monto, 'tip' => 0, 'taxes' => []],
                'metadata' => ['reference' => $referencia],
                'payment_method' => 'CARD',
                'integration' => 'API_INTEGRATIONS',
            ],
        ];
    }

    /** @param array<string, mixed> $aviso */
    public static function avisar(array $aviso, ?string $llave = null): TestResponse
    {
        $cuerpo = (string) json_encode($aviso);

        return test()->call('POST', '/v1/webhooks/bold', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_BOLD_SIGNATURE' => hash_hmac('sha256', base64_encode($cuerpo), $llave ?? self::LLAVE),
        ], $cuerpo);
    }

    // En la plantilla viene apagado y el Mostrador solo ofrece el datáfono que esté encendido.
    public static function encender(): void
    {
        DB::table('payment_methods')->where('id', 8)->update(['status' => 1, 'only_testers' => false]);
        MediosDePago::olvidar();
    }

    // Un datáfono guardado por la tienda y, si se dice, los domiciliarios que lo llevan.
    public static function guardar(int $negocio, string $serial, User ...$domis): int
    {
        $id = (int) DB::table('bold_terminals')->insertGetId(['business_id' => $negocio, 'serial' => $serial,
            'model' => 'N86', 'name' => 'Datáfono '.$serial]);

        foreach ($domis as $domi) {
            DB::table('courier_bold_terminal')->insert(['courier_id' => Flota::domiId($domi), 'bold_terminal_id' => $id]);
        }

        return $id;
    }

    // Un pedido en efectivo, ya en camino con ese domiciliario: listo para cobrar en la puerta.
    public static function enCamino(Pedidos $e, ?User $domi = null, int $unidades = 2): int
    {
        $domi ??= $e->domi;
        $id = Flota::aceptado($e, $unidades);
        $e->mover($e->dueno, $id, 3, ['user_id' => $domi->getKey()])->assertOk();

        return $id;
    }

    public static function referencia(int $venta): string
    {
        return (string) DB::table('payment_intents')->where('sale_id', $venta)->where('provider_reference', 'like', 'DAT-%')
            ->orderByDesc('id')->value('provider_reference');
    }
}
