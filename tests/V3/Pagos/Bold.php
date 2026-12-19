<?php

declare(strict_types=1);

namespace Tests\V3\Pagos;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

// Un Bold de mentira: nunca se llama a la pasarela de verdad; la firma usa un secreto de prueba.
final class Bold
{
    public const SECRETO = 'secreto-de-prueba';

    // Lo que contesta la consulta de estado: APPROVED, REJECTED, PROCESSING o `caida` (500).
    public static string $estado = 'APPROVED';

    public static ?float $monto = null;

    // Lo que dice Bold de una referencia en particular (`status` y `monto`), por encima de lo general.
    /** @var array<string, array{status?: string, monto?: float}> */
    public static array $porReferencia = [];

    // Como Bold de verdad: la consulta devuelve lo que se mandó a cobrar, no lo que guardó la base.
    /** @var array<string, array<string, mixed>> */
    public static array $cobrado = [];

    // Como la escribe Bold de verdad; `null` la quita, para la consulta que no trae monto o moneda.
    public static ?string $moneda = 'COP (Colombian Pesos)';

    public static bool $sinMonto = false;

    // Con esto la pasarela no abre el cobro (500 al crear el intento).
    public static bool $cerrada = false;

    // Con esto el cobro se corta por tiempo: no se sabe si Bold alcanzó a cobrar.
    public static bool $sinRespuesta = false;

    // Lo que dice Bold del reembolso solicitado: PROCESSING, APPROVED, REJECTED o `caida` (500).
    public static string $reembolso = 'PROCESSING';

    public static function falso(): void
    {
        self::$estado = 'APPROVED';
        self::$monto = null;
        self::$porReferencia = [];
        self::$cobrado = [];
        self::$moneda = 'COP (Colombian Pesos)';
        self::$sinMonto = false;
        self::$cerrada = false;
        self::$sinRespuesta = false;
        self::$reembolso = 'PROCESSING';
        config([
            'services.bold.base_url' => 'https://bold.prueba',
            'services.bold.webhook_secret' => self::SECRETO,
            'services.bold.entorno' => 'produccion',
        ]);

        Http::fake(function (Request $r) {
            $ruta = (string) parse_url($r->url(), PHP_URL_PATH);

            return match (true) {
                $ruta === '/v1/payment-intent' => self::$cerrada
                    ? Http::response(['errors' => ['no']], 500)
                    : Http::response(['payload' => ['status' => 'ACTIVE']], 201),
                $ruta === '/v1/payment' && self::$sinRespuesta => Http::failedConnection('cURL error 28: timed out'),
                // Bold rechaza el cobro si el valor de los metadatos no tiene entre 2 y 60 caracteres.
                $ruta === '/v1/payment' && ! self::metadatosValidos($r->data()) => Http::response(['errors' => [['code' => 'BAD_REQUEST', 'message' => 'metadata.value']]], 400),
                $ruta === '/v1/payment' => Http::response(['payload' => self::cobro($r->data())]),
                $ruta === '/v1/payment/void' => Http::response(['payload' => ['status' => 'VOIDED']]),
                $ruta === '/v1/payment/refund' => Http::response(['payload' => ['refund_id' => 'RF-1', 'status' => 'PROCESSING']]),
                str_starts_with($ruta, '/v1/payment/refund/') => self::$reembolso === 'caida'
                    ? Http::response(['errors' => ['caída']], 500)
                    : Http::response(['payload' => ['status' => self::$reembolso]]),
                str_starts_with($ruta, '/v1/payment/') => self::estado(substr($ruta, strlen('/v1/payment/'))),
                default => Http::response([], 404),
            };
        });
    }

    /** @param array<string, mixed> $datos */
    private static function metadatosValidos(array $datos): bool
    {
        $valor = (string) ($datos['metadata']['value'] ?? '');

        return ! isset($datos['metadata']) || (mb_strlen($valor) >= 2 && mb_strlen($valor) <= 60);
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private static function cobro(array $datos): array
    {
        $medio = $datos['payment_method']['name'] ?? 'QR';
        self::$cobrado[(string) $datos['reference_id']] = (array) ($datos['amount'] ?? []);

        return [
            'transaction_id' => 'TX-'.$datos['reference_id'],
            'status' => 'PROCESSING',
            'next_actions' => match ($medio) {
                'PSE' => ['redirect_url' => 'https://banco.prueba/pse'],
                'QR' => ['qr_payload' => 'QR-'.$datos['reference_id'], 'expires_in' => 600],
                default => [],
            },
        ];
    }

    private static function estado(string $referencia): mixed
    {
        $estado = self::$porReferencia[$referencia]['status'] ?? self::$estado;

        if ($estado === 'caida') {
            return Http::response(['errors' => ['caída']], 500);
        }

        $monto = self::$porReferencia[$referencia]['monto'] ?? self::$monto ?? self::$cobrado[$referencia]['total_amount']
            ?? (float) DB::table('payment_intents')->where('provider_reference', $referencia)->value('amount');
        $importe = array_filter(['total_amount' => $monto, 'currency' => self::$moneda], fn ($v) => $v !== null);

        return Http::response(['payload' => array_filter([
            'status' => $estado,
            'transaction_id' => 'TX-'.$referencia,
            'amount' => self::$sinMonto ? null : $importe,
        ], fn ($v) => $v !== null)]);
    }

    /** @param array<string, mixed> $extra */
    public static function avisar(string $referencia, string $tipo = 'SALE_APPROVED', ?string $firma = null, array $extra = []): TestResponse
    {
        $cuerpo = (string) json_encode($extra + [
            'id' => 'evt-'.$referencia.'-'.$tipo,
            'type' => $tipo,
            'subject' => 'TX-'.$referencia,
            'data' => ['metadata' => ['reference' => $referencia]],
        ]);

        return test()->call('POST', '/v1/webhooks/bold', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_BOLD_SIGNATURE' => $firma ?? hash_hmac('sha256', base64_encode($cuerpo), self::SECRETO),
        ], $cuerpo);
    }

    public static function referencia(int $venta): string
    {
        return (string) DB::table('payment_intents')->where('sale_id', $venta)->orderByDesc('id')->value('provider_reference');
    }
}
