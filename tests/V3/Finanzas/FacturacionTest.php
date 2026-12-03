<?php

declare(strict_types=1);

use App\Models\Invoice\Invoice;
use App\Services\FacturaService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

// Dos arroces entregados por el domiciliario de la tienda: la entrega emite el comprobante.
function entregadoConComprobante(): array
{
    $e = Pedidos::armar();
    $id = Flota::despachado($e, null, 2);
    Flota::entregar($e, $id, $e->domi);

    return [$e, $id];
}

// La emisión se cae al entregar: el rol de la app ya no puede borrar facturas para simularlo.
function entregadoSinComprobante(Pedidos $e): int
{
    $id = Flota::despachado($e);
    test()->mock(FacturaService::class, fn ($m) => $m->shouldReceive('emitirPara')->andThrow(new RuntimeException('caída')));
    Flota::entregar($e, $id, $e->domi);
    app()->forgetInstance(FacturaService::class);

    return $id;
}

it('al entregar se emite el comprobante con los montos de la venta V3 y la foto del pedido', function () {
    [$e, $id] = entregadoConComprobante();

    $venta = DB::table('sales')->where('id', $id)->first();
    $f = Invoice::where('sale_id', $id)->firstOrFail();

    expect($f->invoice_number)->toMatch('/^FV-\d{4}-\d{6}$/')
        ->and($f->business_id)->toBe($e->negocio->id)
        ->and($f->status)->toBe(FacturaService::EMITIDA)
        ->and($f->subtotal)->toBe('7000.00')
        ->and($f->delivery_fee)->toBe(number_format((float) $venta->delivery_fee, 2, '.', ''))
        ->and($f->courier_fee)->toBe(number_format((float) $venta->courier_fee, 2, '.', ''))
        ->and($f->total)->toBe(number_format((float) $venta->total, 2, '.', ''))
        ->and($f->payment_id)->toBe((int) DB::table('payments')->where('sale_id', $id)->where('status', 'succeeded')->value('id'))
        ->and($f->snapshot['negocio']['nombre'])->toBe($e->negocio->name)
        ->and($f->snapshot['comprador']['nombre'])->toBe($e->vecino->name)
        ->and($f->snapshot['comprador']['entrega'])->toBe('Casa azul, Calle 10 # 5-20')
        ->and($f->snapshot['entrega']['domiciliario'])->toBe($e->domi->name)
        ->and($f->snapshot['entrega']['medio_pago'])->toBe('Efectivo')
        ->and($f->snapshot['renglones'])->toEqual([[
            'producto' => $e->arroz->product->name, 'cantidad' => 2, 'unidad' => 'unidad',
            'precio_unit' => 3500, 'importe' => 7000,
        ]]);

    // Pedirlo otra vez no da un segundo papel.
    expect(app(FacturaService::class)->emitirPara($id)?->id)->toBe($f->id)
        ->and(Invoice::where('sale_id', $id)->count())->toBe(1);
});

it('el comprador y la tienda ven su comprobante, con las claves de antes y el PDF firmado', function () {
    [$e, $id] = entregadoConComprobante();
    $f = Invoice::where('sale_id', $id)->firstOrFail();
    $claves = ['invoice_id', 'invoice_number', 'invoice_date', 'order_id', 'subtotal', 'descuento', 'domicilio',
        'iva', 'total', 'currency', 'anulado', 'snapshot', 'pdf_url'];

    Sanctum::actingAs($e->vecino);
    $r = $this->getJson("/v1/orders/{$id}/comprobante")->assertOk()
        ->assertJsonPath('invoice_id', $f->id)->assertJsonPath('order_id', $id)
        ->assertJsonPath('subtotal', '7000.00')->assertJsonPath('anulado', false);
    expect(array_keys($r->json()))->toBe($claves);

    Sanctum::actingAs($e->dueno);
    $this->getJson("/v1/negocio/pedidos/{$id}/comprobante")->assertOk()
        ->assertJsonPath('invoice_number', $f->invoice_number);

    $pdf = parse_url((string) $r->json('pdf_url'));
    $this->get($pdf['path'].'?'.$pdf['query'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

it('otra tienda y otro vecino no leen el comprobante ajeno; lo no entregado no tiene', function () {
    [, $id] = entregadoConComprobante();
    [$otroDueno] = Tiendas::conDueno();

    Sanctum::actingAs($otroDueno);
    $this->getJson("/v1/negocio/pedidos/{$id}/comprobante")->assertNotFound();

    Sanctum::actingAs(Personas::con(1));
    $this->getJson("/v1/orders/{$id}/comprobante")->assertNotFound();

    $e = Pedidos::armar();
    $abierto = Flota::aceptado($e);
    Sanctum::actingAs($e->vecino);
    $this->getJson("/v1/orders/{$abierto}/comprobante")->assertNotFound()
        ->assertJsonPath('message', 'El comprobante se emite cuando el pedido se entrega.');
    expect(Invoice::where('sale_id', $abierto)->exists())->toBeFalse();
});

it('el panel lista, muestra, descarga y anula sin borrar; anular dos veces responde 422', function () {
    [$e, $id] = entregadoConComprobante();
    $f = Invoice::where('sale_id', $id)->firstOrFail();
    Sanctum::actingAs(Personas::con(4));

    $lista = $this->getJson("/v1/admin/invoices?business_id={$e->negocio->id}&page=1")->assertOk();
    expect($lista->json('data.0.invoice_id'))->toBe($f->id)
        ->and($lista->json('data.0.orderSales_id'))->toBe($id)
        ->and($lista->json('data.0.business_name'))->toBe($e->negocio->name)
        ->and($lista->json('data.0.buyer_name'))->toBe($e->vecino->name)
        ->and($lista->json('data.0.state'))->toBe(1)
        ->and($lista->json('summary.emitidas'))->toBe(1)
        ->and($lista->json('summary.sin_comprobante'))->toBe(0)
        ->and(array_keys($lista->json('data.0')))->toBe([
            'invoice_id', 'invoice_number', 'invoice_date', 'orderSales_id', 'subtotal', 'descuento', 'domicilio',
            'total', 'currency', 'state', 'void_reason', 'voided_at', 'payment_provider', 'payment_reference',
            'busines_id', 'business_name', 'business_logo', 'buyer_name',
        ]);
    $this->getJson("/v1/admin/invoices?search={$id}&page=1")->assertOk()->assertJsonPath('meta.total', 1);

    $ficha = $this->getJson("/v1/admin/invoices/{$f->id}")->assertOk();
    expect(array_keys($ficha->json()))->toBe([
        'invoice_id', 'orderSales_id', 'busines_id', 'buyer_id', 'payments_id', 'payment_provider', 'payment_reference',
        'invoice_number', 'invoice_date', 'subtotal', 'descuento', 'domicilio', 'domiciliary_fee', 'iva', 'total',
        'currency', 'snapshot', 'state', 'void_reason', 'voided_at', 'voided_by', 'notes', 'created_at', 'updated_at',
    ]);
    $this->get("/v1/admin/invoices/{$f->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

    $this->putJson("/v1/admin/invoices/{$f->id}/anular", ['motivo' => 'Se facturó dos veces'])->assertOk()
        ->assertJsonPath('invoice.state', 0)->assertJsonPath('invoice.void_reason', 'Se facturó dos veces');
    $this->putJson("/v1/admin/invoices/{$f->id}/anular", ['motivo' => 'Otra vez'])->assertStatus(422);

    $anulada = Invoice::findOrFail($f->id);
    expect($anulada->voided_at)->not->toBeNull()->and($anulada->voided_by)->not->toBeNull()
        ->and($anulada->invoice_number)->toBe($f->invoice_number);
    $this->getJson("/v1/admin/invoices?business_id={$e->negocio->id}&estado=anuladas&page=1")->assertOk()
        ->assertJsonPath('summary.anuladas', 1)->assertJsonPath('summary.facturado', 0);
});

it('el panel anula en lote saltando las ya anuladas y emite lo que quedó sin comprobante', function () {
    [$e, $id] = entregadoConComprobante();
    $otro = Flota::despachado($e);
    Flota::entregar($e, $otro, $e->domi);
    $ids = Invoice::whereIn('sale_id', [$id, $otro])->pluck('id')->all();
    $admin = Personas::con(4);
    Sanctum::actingAs($admin);

    $this->putJson("/v1/admin/invoices/{$ids[0]}/anular", ['motivo' => 'Error de precios'])->assertOk();
    $this->putJson('/v1/admin/invoices/anular-lote', ['ids' => $ids, 'motivo' => 'Corte repetido'])->assertOk()
        ->assertJsonPath('voided', 1)->assertJsonPath('skipped', 1);
    expect(Invoice::whereIn('id', $ids)->where('status', FacturaService::ANULADA)->count())->toBe(2);

    // Un pedido entregado al que la emisión se le escapó: el contador lo ve y el botón lo emite.
    $tercero = entregadoSinComprobante($e);
    Sanctum::actingAs($admin);
    $this->getJson("/v1/admin/invoices?business_id={$e->negocio->id}")->assertOk()
        ->assertJsonPath('summary.sin_comprobante', 1);

    $this->postJson("/v1/admin/invoices/emitir-pendientes?business_id={$e->negocio->id}")->assertOk()
        ->assertJsonPath('emitidas', 1)->assertJsonPath('faltan', 0);
    $this->postJson("/v1/admin/invoices/emitir-pendientes?business_id={$e->negocio->id}")->assertOk()
        ->assertJsonPath('emitidas', 0);
    expect(Invoice::where('sale_id', $tercero)->exists())->toBeTrue();
});

it('el comando facturas:emitir recupera las entregas sin comprobante', function () {
    $id = entregadoSinComprobante(Pedidos::armar());
    expect(Invoice::where('sale_id', $id)->exists())->toBeFalse();

    $this->artisan('facturas:emitir')->assertSuccessful();

    expect(Invoice::where('sale_id', $id)->exists())->toBeTrue();
});
