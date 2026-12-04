<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\Invoice\Invoice;
use App\Services\FacturaService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

function comprobanteNuevo(Pedidos $e, array $extra = []): Invoice
{
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], $extra)->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    Flota::entregar($e, $id, $e->domi);

    return Invoice::where('sale_id', $id)->firstOrFail();
}

function delArea(string $area, string $nivel = Area::NIVEL_GESTOR): void
{
    Sanctum::actingAs(Personas::con(4, ['area' => $area, 'nivel' => $nivel]));
}

it('el consecutivo no tiene huecos y lleva el año', function () {
    $e = Pedidos::armar();
    $numeros = collect(range(1, 3))->map(fn () => comprobanteNuevo($e)->invoice_number);

    $secuencia = $numeros->map(fn ($n) => (int) substr($n, -6))->all();
    expect($numeros->every(fn ($n) => str_starts_with($n, 'FV-'.now()->year.'-')))->toBeTrue()
        ->and($secuencia)->toBe([$secuencia[0], $secuencia[0] + 1, $secuencia[0] + 2]);
});

it('el desglose cuadra con el total, también con descuento', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/negocio/promociones', ['texto' => 'Arroz al 20%', 'tipo' => 'porcentaje', 'porcentaje' => 20, 'hasta' => 'semana'])
        ->assertCreated();

    $f = comprobanteNuevo($e);

    expect((float) $f->discount)->toBe(1400.0)
        ->and(round((float) $f->subtotal + (float) $f->delivery_fee - (float) $f->discount, 2))->toBe((float) $f->total);
});

it('anular exige un motivo de verdad, también en lote, y el lote tiene techo', function () {
    $f = comprobanteNuevo(Pedidos::armar());
    delArea('contabilidad');

    $this->putJson("/v1/admin/invoices/{$f->id}/anular", [])->assertStatus(422)->assertJsonValidationErrors('motivo');
    $this->putJson("/v1/admin/invoices/{$f->id}/anular", ['motivo' => 'abc'])->assertStatus(422);
    $this->putJson('/v1/admin/invoices/anular-lote', ['ids' => [$f->id], 'motivo' => 'abc'])->assertStatus(422);
    $this->putJson('/v1/admin/invoices/anular-lote', ['ids' => range(1, 51), 'motivo' => 'Un motivo suficientemente largo'])
        ->assertStatus(422)->assertJsonValidationErrors('ids');

    expect($f->fresh()->status)->toBe(FacturaService::EMITIDA);
});

it('quien solo consulta ve los comprobantes pero no anula ni emite', function () {
    $e = Pedidos::armar();
    $f = comprobanteNuevo($e);
    delArea('contabilidad', Area::NIVEL_CONSULTA);

    $this->getJson("/v1/admin/invoices/{$f->id}")->assertOk();
    $this->putJson("/v1/admin/invoices/{$f->id}/anular", ['motivo' => 'No debería poder'])->assertForbidden();
    $this->putJson('/v1/admin/invoices/anular-lote', ['ids' => [$f->id], 'motivo' => 'No debería poder'])->assertForbidden();
    $this->postJson('/v1/admin/invoices/emitir-pendientes')->assertForbidden();

    expect($f->fresh()->status)->toBe(FacturaService::EMITIDA);
});

it('un área sin el módulo de facturas no las ve', function () {
    $f = comprobanteNuevo(Pedidos::armar());
    delArea('marketing');

    $this->getJson('/v1/admin/invoices')->assertForbidden();
    $this->getJson("/v1/admin/invoices/{$f->id}")->assertForbidden();
});

it('el comprobante no lleva la marca de la plataforma: quien vende es la tienda', function () {
    $f = comprobanteNuevo(Pedidos::armar());

    $html = view('documentos.factura', [
        'f' => $f, 'snapshot' => $f->snapshot,
        'empresa' => ['nombre' => 'MARCAVA S.A.S.', 'nit' => '900', 'plataforma' => "VeciPa'Ya"],
    ])->render();

    expect($html)->not->toContain("VeciPa'Ya")->and($html)->toContain(e($f->snapshot['negocio']['nombre']));
});

it('consultar no emite ni anula nada', function () {
    $e = Pedidos::armar();
    $f = comprobanteNuevo($e);
    delArea('contabilidad');
    $antes = DB::table('invoices')->count();

    $this->getJson('/v1/admin/invoices')->assertOk();
    $this->getJson("/v1/admin/invoices/{$f->id}")->assertOk();

    expect(DB::table('invoices')->count())->toBe($antes)->and($f->fresh()->status)->toBe(FacturaService::EMITIDA);
});
