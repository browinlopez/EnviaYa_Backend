<?php

declare(strict_types=1);

use App\Services\BilleteraDeDomicilios;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

it('la central otorga domicilios gratis y se ven en el saldo', function () {
    $cliente = Personas::con(1);
    Sanctum::actingAs(Personas::con(4));

    $this->postJson("/v1/admin/users/{$cliente->getKey()}/delivery-credits", ['cantidad' => 2, 'dias' => 30, 'motivo' => 'compensacion'])
        ->assertCreated()->assertJsonPath('saldo', 2);

    $r = $this->getJson("/v1/admin/users/{$cliente->getKey()}/delivery-credits")->assertOk();
    expect($r->json('saldo'))->toBe(2)
        ->and(collect($r->json('creditos'))->pluck('estado')->unique()->all())->toBe(['vigente'])
        ->and(collect($r->json('creditos'))->pluck('reason')->unique()->all())->toBe(['compensacion']);
});

it('revoca uno sin usar y no deja revocar uno ya usado', function () {
    $cliente = Personas::con(1);
    app(BilleteraDeDomicilios::class)->otorgar((int) $cliente->getKey(), 2, null, 'cortesia');
    [$libre, $usado] = DB::table('delivery_credits')->where('user_id', $cliente->getKey())->orderBy('id')->pluck('id')->all();
    $venta = Flota::aceptado(Pedidos::armar(), 1);
    DB::table('delivery_credits')->where('id', $usado)->update(['used_sale_id' => $venta, 'used_at' => now()]);
    Sanctum::actingAs(Personas::con(4));

    $this->postJson("/v1/admin/delivery-credits/{$libre}/revocar")->assertOk()->assertJsonPath('saldo', 0);
    $this->postJson("/v1/admin/delivery-credits/{$usado}/revocar")->assertStatus(422);
    expect($this->getJson("/v1/admin/users/{$cliente->getKey()}/delivery-credits")->json('creditos.1.estado'))->toBe('revocado');
});

it('no otorga más de diez a la vez ni con un motivo inventado', function () {
    $cliente = Personas::con(1);
    Sanctum::actingAs(Personas::con(4));

    $this->postJson("/v1/admin/users/{$cliente->getKey()}/delivery-credits", ['cantidad' => 11, 'motivo' => 'compensacion'])
        ->assertStatus(422)->assertJsonValidationErrors(['cantidad']);
    $this->postJson("/v1/admin/users/{$cliente->getKey()}/delivery-credits", ['cantidad' => 1, 'motivo' => 'porque_si'])
        ->assertStatus(422)->assertJsonValidationErrors(['motivo']);
});
