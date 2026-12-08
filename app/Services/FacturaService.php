<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Invoice\Invoice;
use App\Models\Order\OrdersSales;
use App\Models\Order\OrdersSalesDetail;
use App\Models\Payment\Payment;
use App\Support\DatosDelEmisor;
use App\Support\ImporteDeLinea;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

// Comprobante interno del pedido entregado (no es factura DIAN): número, fecha y foto de los datos.
class FacturaService
{
    // Dos entregas a la vez pueden pedir el mismo número: el índice único decide y se reintenta.
    private const INTENTOS = 5;

    public const EMITIDA = 1;

    public const ANULADA = 0;

    // PostgreSQL dice 23505 en la violación de unicidad; MySQL decía 23000.
    private const CHOQUES = ['23000', '23505'];

    // Idempotente: el disparador es el cambio de estado y un reintento no puede dar dos comprobantes.
    public function emitirPara(int $pedidoId): ?Invoice
    {
        $existente = Invoice::where('sale_id', $pedidoId)->first();

        if ($existente) {
            return $existente;
        }

        $pedido = OrdersSales::query()->confirmados()
            ->with(['business.organization', 'buyer.user', 'direccion', 'details', 'pago.method'])
            ->find($pedidoId);

        // Solo lo entregado: un pedido en camino todavía puede cancelarse.
        if (! $pedido || $pedido->state !== OrdersSales::ENTREGADO) {
            return null;
        }

        $pago = Payment::where('sale_id', $pedidoId)->whereIn('status', Payment::COBRADOS)->orderByDesc('id')->first();
        $fecha = Carbon::parse($pedido->delivery_date ?? $pedido->sale_date ?? now());
        $negocio = $pedido->business;
        $comprador = $pedido->buyer?->user;

        return $this->insertarConConsecutivo($fecha, [
            'sale_id' => $pedidoId,
            'business_id' => $pedido->business_id,
            'buyer_id' => $pedido->buyer_id,
            'payment_id' => $pago?->id,
            'payment_provider' => $pago?->provider,
            'payment_reference' => $pago?->provider_payment_id,
            'invoice_date' => $fecha,
            'subtotal' => round((float) $pedido->subtotal, 2),
            'discount' => round((float) $pedido->discount, 2),
            'delivery_fee' => round((float) $pedido->delivery_fee, 2),
            'courier_fee' => round((float) $pedido->courier_fee, 2),
            // En cero a propósito: el catálogo no dice la tarifa de cada producto y un IVA inventado engaña.
            'iva' => 0,
            'total' => round((float) $pedido->total, 2),
            'currency' => $pedido->currency ?: 'COP',
            'status' => self::EMITIDA,
            'snapshot' => [
                'negocio' => [
                    'nombre' => $negocio?->name,
                    'nit' => $negocio?->NIT,
                    'razon_social' => $negocio?->razonSocial_DCD,
                    'direccion' => $negocio?->address,
                    'telefono' => $negocio?->phone,
                ],
                'comprador' => [
                    'nombre' => $comprador?->name,
                    'telefono' => $comprador?->phone,
                    // La copia que guardó la venta: si el vecino cambia su dirección, el papel no cambia.
                    'entrega' => $pedido->direccion?->address_line,
                ],
                'entrega' => [
                    'domiciliario' => $pedido->domiciliary?->user?->name,
                    'fecha' => $fecha->toDateTimeString(),
                    'medio_pago' => $pedido->pago?->method?->name,
                ],
                // Lo pesado se factura por lo pesado (`qty_final`), nunca por `amount`, que ahí vale 1.
                'renglones' => $pedido->details->map(fn (OrdersSalesDetail $r) => [
                    'producto' => $r->product_name ?: "Producto #{$r->product_id}",
                    'cantidad' => ImporteDeLinea::cantidad($r),
                    'unidad' => $r->sale_unit,
                    'precio_unit' => round((float) $r->unit_price, 2),
                    'importe' => ImporteDeLinea::de($r),
                ])->all(),
            ],
        ]);
    }

    /** @param array<string, mixed> $datos */
    private function insertarConConsecutivo(Carbon $fecha, array $datos): Invoice
    {
        for ($intento = 1; $intento <= self::INTENTOS; $intento++) {
            try {
                return DB::transaction(function () use ($fecha, $datos) {
                    $datos['invoice_number'] = $this->siguienteNumero($fecha->year);

                    return Invoice::create($datos);
                });
            } catch (QueryException $e) {
                if (! in_array((string) $e->getCode(), self::CHOQUES, true) || $intento === self::INTENTOS) {
                    throw $e;
                }

                // El choque pudo ser la venta (ya tiene comprobante) o el número (se pide otro).
                $yaEsta = Invoice::where('sale_id', $datos['sale_id'])->first();

                if ($yaEsta) {
                    return $yaEsta;
                }

                usleep(random_int(10_000, 60_000));
            }
        }

        throw new RuntimeException('No se pudo reservar un número de factura.');
    }

    // `FV-2026-000123`: el año va en el número para que el consecutivo reinicie.
    private function siguienteNumero(int $anio): string
    {
        $prefijo = "FV-{$anio}-";

        $ultimo = DB::table('invoices')
            ->where('invoice_number', 'like', $prefijo.'%')
            ->orderByDesc('invoice_number')
            ->value('invoice_number');

        $consecutivo = $ultimo ? ((int) substr((string) $ultimo, strlen($prefijo))) + 1 : 1;

        return $prefijo.str_pad((string) $consecutivo, 6, '0', STR_PAD_LEFT);
    }

    // No se borra: un hueco en el consecutivo es lo que un comprobante no puede tener.
    public function anular(Invoice $factura, string $motivo, ?int $usuarioId): Invoice
    {
        if ($factura->estaAnulada()) {
            throw new RuntimeException('Esta factura ya está anulada.');
        }

        $factura->forceFill([
            'status' => self::ANULADA,
            'void_reason' => trim($motivo),
            'voided_at' => now(),
            'voided_by' => $usuarioId,
        ])->save();

        return $factura->fresh() ?? $factura;
    }

    /** El PDF del comprobante, armado con la foto guardada. */
    public function pdf(Invoice $factura): string
    {
        // Solo el NIT sale en el papel: avisar del resto de datos del emisor sería ruido.
        if (in_array('CONTRATO_NIT', DatosDelEmisor::faltantes(), true)) {
            Log::warning('Comprobante emitido sin el NIT de la empresa', [
                'factura' => $factura->getKey(),
                'faltan' => [DatosDelEmisor::descripcion('CONTRATO_NIT')],
                'se_arregla_en' => 'variables de entorno del despliegue',
            ]);
        }

        $html = view('documentos.factura', [
            'f' => $factura,
            'snapshot' => $factura->snapshot ?? [],
            'empresa' => [
                'nombre' => config('services.contrato.empresa'),
                'nit' => config('services.contrato.nit'),
                'plataforma' => config('services.contrato.plataforma'),
            ],
        ])->render();

        $opciones = new Options;
        $opciones->set('defaultFont', 'DejaVu Sans');
        // Nada externo: el documento tiene que salir igual sin red.
        $opciones->set('isRemoteEnabled', false);
        $opciones->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($opciones);
        $dompdf->loadHtml($html, 'UTF-8');
        // Media carta: es un comprobante de entrega, no un contrato.
        $dompdf->setPaper([0, 0, 396, 612], 'portrait');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    public function nombreArchivo(Invoice $factura): string
    {
        return 'comprobante-'.str_replace(['/', ' '], '-', $factura->invoice_number).'.pdf';
    }
}
