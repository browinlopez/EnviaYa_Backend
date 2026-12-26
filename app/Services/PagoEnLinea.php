<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentIntent;
use App\Models\Payment\PaymentTransaction;
use App\Models\User\UserAddress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// ADR-006 §2: intento, transacción y pago pendiente con Bold; solo el aviso verificado lo cobra.
class PagoEnLinea
{
    // Tarjeta, PSE (el 4, «transferencia» en la tabla), QR y Nequi (el 6, «pago móvil»).
    public const CON_PASARELA = [2, 4, 5, 6];

    public const PSE = 4;

    public const QR = 5;

    public const NEQUI = 6;

    // El datáfono de Bold que lleva el domiciliario: se cobra en la puerta y la plata entra por Bold.
    public const DATAFONO = 8;

    // Lo que entra por Bold en la puerta o el mostrador: la plata es de VeciPa'Ya, no de la caja.
    public const DE_BOLD = [self::QR, self::DATAFONO];

    // Los tipos de documento que Bold acepta del pagador de PSE.
    public const DOCUMENTOS = ['CEDULA', 'CEDULA_EXTRANJERIA', 'NIT', 'PASAPORTE', 'PPT'];

    // Lo que se cobra en la puerta: efectivo, o el datáfono que lleva el domiciliario.
    public const CONTRA_ENTREGA = [1, self::DATAFONO];

    public const CREDITO_DE_TIENDA = [CreditoDeTienda::METODO];

    public const PROVEEDOR = 'bold';

    // Por dónde entró la plata de Bold: Contabilidad cuadra cada canal contra su extracto.
    public const CANALES = ['qr' => [self::QR], 'datafono' => [self::DATAFONO], 'enlace' => [2, self::PSE], 'nequi' => [self::NEQUI]];

    private const DISPOSITIVO = [
        'device_type' => 'MOBILE', 'os' => 'Android', 'model' => 'ReactNative', 'browser' => 'MobileApp',
        'java_enabled' => false, 'language' => 'es', 'color_depth' => 24, 'screen_height' => 800,
        'screen_width' => 400, 'time_zone_offset' => -300,
    ];

    /** @return list<int> */
    public static function metodosQueSeCobran(): array
    {
        return array_merge(self::CONTRA_ENTREGA, self::CON_PASARELA, self::CREDITO_DE_TIENDA);
    }

    // El canal de Bold de un método de pago, en SQL; null si no entra por Bold.
    public static function canalSql(string $columnaMetodo): string
    {
        $casos = '';
        foreach (self::CANALES as $canal => $metodos) {
            $casos .= " WHEN {$columnaMetodo} IN (".implode(', ', $metodos).") THEN '{$canal}'";
        }

        return "(CASE{$casos} END)";
    }

    public function __construct(private readonly BoldService $bold) {}

    // Dentro de la transacción del pedido: el cobro deja sus filas antes de que Bold sepa de él.
    /** @param array<string, mixed>|null $medio */
    public function prepararCobro(OrdersSales $venta, int $metodoId, ?array $medio = null): Payment
    {
        return $this->preparar($venta, 'ORD-', "Pago orden #{$venta->id}", $metodoId, $this->medio($metodoId, $medio ?? []));
    }

    // Después del commit: el monto es el total del servidor, nunca el del carrito.
    /**
     * @param  array<string, mixed>|null  $medio
     * @param  array<string, mixed>|null  $pagador
     */
    public function cobrar(Payment $pago, ?array $medio = null, ?array $pagador = null): Payment
    {
        $venta = OrdersSales::with('buyer.user', 'direccion', 'business')->findOrFail($pago->sale_id);
        $usuario = $venta->buyer?->user;
        $direccion = [
            'street1' => $venta->direccion->address_line ?? ($venta->business->address ?? 'Recoge en el negocio'),
            'street2' => '',
            'city' => $venta->direccion?->municipality_name,
            'zip_code' => '130001',
            'province' => $this->departamento($venta->direccion?->user_address_id),
            'country' => 'CO',
            'phone' => $usuario->phone ?? '3000000000',
        ];
        $cliente = [
            'name' => $usuario->name ?? 'Cliente',
            'phone' => $usuario->phone ?? '3000000000',
            'email' => $usuario->email ?? 'correo@ejemplo.com',
        ];

        return $this->enviar($pago, $cliente + ['billing_address' => $direccion],
            $this->pagador($cliente + ['billing_address' => $direccion], $pagador ?? []),
            $this->medio((int) $pago->payment_method_id, $medio ?? []),
            // Bold exige entre 2 y 60 caracteres en el valor: el pedido 1 a 9 solo tenía uno.
            ['key' => 'order_id', 'value' => 'ORD-'.$venta->id],
        );
    }

    // Del cuerpo solo se toma el documento: nombre, correo y dirección salen de la cuenta.
    /**
     * @param  array<string, mixed>  $cliente
     * @param  array<string, mixed>  $delCuerpo
     * @return array<string, mixed>
     */
    private function pagador(array $cliente, array $delCuerpo): array
    {
        $tipo = in_array($delCuerpo['document_type'] ?? null, self::DOCUMENTOS, true) ? $delCuerpo['document_type'] : 'CEDULA';
        $numero = preg_replace('/[^0-9A-Za-z]/', '', (string) ($delCuerpo['document_number'] ?? '')) ?: '1234567890';

        return $cliente + [
            'person_type' => $tipo === 'NIT' ? 'LEGAL_PERSON' : 'NATURAL_PERSON',
            'document_type' => $tipo,
            'document_number' => $numero,
        ];
    }

    // La venta guarda solo el municipio; el departamento sale de la dirección de la persona.
    private function departamento(?int $direccionId): ?string
    {
        if ($direccionId === null) {
            return null;
        }

        return UserAddress::with('municipality.department')->find($direccionId)?->municipality?->department?->name;
    }

    // Las filas se confirman antes de llamar a Bold: un cobro nunca queda sin intento ni pago.
    /**
     * @param  array<string, mixed>  $cliente
     * @param  array<string, mixed>  $pagador
     * @param  array<string, mixed>  $medio
     * @param  array<string, string>  $metadatos
     */
    public function abrir(
        OrdersSales $venta,
        string $prefijo,
        string $descripcion,
        int $metodoId,
        array $cliente,
        array $pagador,
        array $medio,
        array $metadatos,
    ): Payment {
        $pago = DB::transaction(fn () => $this->preparar($venta, $prefijo, $descripcion, $metodoId, $medio));

        return $this->enviar($pago, $cliente, $pagador, $medio, $metadatos);
    }

    // Intento, transacción y pago pendientes, sin respuesta de Bold todavía.
    /** @param array<string, mixed> $medio */
    private function preparar(OrdersSales $venta, string $prefijo, string $descripcion, int $metodoId, array $medio): Payment
    {
        $referencia = $prefijo.$venta->id.'-'.Str::upper(Str::random(8));
        // Bold cobra pesos enteros y la captura compara exacto: un total con centavos no se cobra.
        if (round((float) $venta->total) !== round((float) $venta->total, 2)) {
            throw new \RuntimeException('El total del pedido tiene centavos y no se puede cobrar en línea.');
        }

        $monto = ['currency' => 'COP', 'total_amount' => (int) round((float) $venta->total)];

        $intento = PaymentIntent::create([
            'sale_id' => $venta->id,
            'provider' => self::PROVEEDOR,
            'provider_reference' => $referencia,
            'amount' => $venta->total,
            'currency' => $venta->currency ?? 'COP',
            'status' => 'pending',
            'payload' => ['reference_id' => $referencia, 'amount' => $monto, 'description' => $descripcion],
        ]);

        $transaccion = PaymentTransaction::create([
            'payment_intent_id' => $intento->id,
            'sale_id' => $venta->id,
            'currency' => $intento->currency,
            'method' => (string) $medio['name'],
            'status' => 'pending',
            'amount' => $venta->total,
        ]);

        $pago = Payment::create([
            'sale_id' => $venta->id,
            'business_id' => $venta->business_id,
            'payment_method_id' => $metodoId,
            'payment_intent_id' => $intento->id,
            'provider' => self::PROVEEDOR,
            'amount' => $venta->total,
            'currency' => $intento->currency,
            'status' => 'pending',
            'idempotency_key' => 'intento:'.$intento->id,
        ]);

        return $pago->setRelation('intent', $intento)->setRelation('transaction', $transaccion);
    }

    /**
     * @param  array<string, mixed>  $cliente
     * @param  array<string, mixed>  $pagador
     * @param  array<string, mixed>  $medio
     * @param  array<string, string>  $metadatos
     */
    private function enviar(Payment $pago, array $cliente, array $pagador, array $medio, array $metadatos): Payment
    {
        $intento = $pago->intent()->firstOrFail();
        $transaccion = PaymentTransaction::where('payment_intent_id', $intento->id)->orderByDesc('id')->firstOrFail();
        $pedido = (array) $intento->payload;
        $referencia = (string) $intento->provider_reference;

        $respuesta = $this->bold->createIntent($pedido + [
            // Por aquí vuelve la persona desde el banco (PSE); Bold la exige en https.
            'callback_url' => rtrim((string) config('services.sitio.url'), '/').'/pago/volver?ref='.$referencia,
            'customer' => $cliente,
        ]);
        $intento->forceFill(['status' => 'active', 'response' => $respuesta])->save();

        $cobro = $this->bold->makePayment([
            'reference_id' => $referencia,
            'payer' => $pagador,
            'payment_method' => $medio,
            'amount' => $pedido['amount'],
            'metadata' => $metadatos,
            'device_fingerprint' => self::DISPOSITIVO,
        ]);
        $transaccion->forceFill([
            'provider_transaction_id' => $cobro['transaction_id'] ?? null,
            'response' => $cobro,
        ])->save();

        return $pago->setRelation('intent', $intento)->setRelation('transaction', $transaccion);
    }

    // Lo que pide cada medio: PSE solo el banco; el QR en base64 para pintarlo tal cual.
    /**
     * @param  array<string, mixed>  $medio
     * @return array<string, mixed>
     */
    private function medio(int $metodoId, array $medio): array
    {
        return match ($metodoId) {
            2 => array_merge(['name' => 'CREDIT_CARD'], $medio),
            self::PSE => [
                'name' => 'PSE',
                'bank_code' => (int) ($medio['bank_code'] ?? 0),
                'bank_name' => (string) ($medio['bank_name'] ?? ''),
            ],
            // Bold le manda la solicitud a la app Nequi de ese celular; ahí se aprueba.
            self::NEQUI => ['name' => 'NEQUI', 'phone' => (string) preg_replace('/\D/', '', (string) ($medio['phone'] ?? ''))],
            default => ['name' => 'QR', 'qr_format' => 'BOLD_BASE64'],
        };
    }
}
