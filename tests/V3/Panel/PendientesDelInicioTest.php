<?php

declare(strict_types=1);

// Lo que pide el Inicio se abre ya filtrado; cerrar sesiones solo toca las propias.

use App\Services\Ajustes;
use App\Services\CatalogoDeProductos;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

it('el filtro de agotados deja solo las ofertas sin saldo', function () {
    $negocio = Tiendas::crear(['name' => 'Agotados V3']);
    $conSaldo = Surtido::oferta($negocio, 2000, 5);
    $agotado = app(CatalogoDeProductos::class)->crearPropio((int) $negocio->id, ['name' => 'Sin saldo V3', 'price' => 500]);
    Sanctum::actingAs(Personas::con(4));

    $ids = collect($this->getJson("/v1/admin/products?business_id={$negocio->id}&agotados=1")
        ->assertOk()->json('data'))->pluck('products_id')->map(fn ($v) => (int) $v);

    expect($ids->all())->toContain((int) $agotado->product_id)
        ->and($ids->all())->not->toContain((int) $conSaldo->product_id);
});

it('el Inicio cuenta los residentes por confirmar y las PQRS sin asignar', function () {
    $c = Conjunto::armar();
    $c->vecino('1', '101', confirmado: false);
    Sanctum::actingAs($yo = Personas::con(4));

    $libre = (int) $this->postJson('/v1/admin/pqrs', [
        'type' => 'peticion', 'channel' => 'llamada', 'priority' => 'baja', 'subject' => 'Libre', 'description' => 'x',
    ])->assertCreated()->json('id');
    $tomada = (int) $this->postJson('/v1/admin/pqrs', [
        'type' => 'peticion', 'channel' => 'llamada', 'priority' => 'baja', 'subject' => 'Tomada', 'description' => 'x',
    ])->assertCreated()->json('id');
    $this->putJson("/v1/admin/pqrs/{$tomada}", ['assigned_to' => $yo->getKey()])->assertOk();

    $todo = collect($this->getJson('/v1/admin/overview?range=7')->assertOk()->json('blocks'))->collapse();
    expect($todo['residents_pending'])->toBeGreaterThanOrEqual(1)
        ->and($todo['pqrs_unassigned'])->toBeGreaterThanOrEqual(1);

    $r = $this->getJson('/v1/admin/pqrs?sin_asignar=1')->assertOk();
    $ids = collect($r->json('data'))->pluck('id')->map(fn ($v) => (int) $v)->all();
    expect($ids)->toContain($libre)->and($ids)->not->toContain($tomada)
        ->and($r->json('summary.sin_asignar'))->toBe(count($ids));
});

it('cierra de una vez las sesiones elegidas, nunca la actual ni las de otro', function () {
    $yo = Personas::con(4);
    $actual = $yo->createToken('panel');
    $a = $yo->createToken('panel')->accessToken->id;
    $b = $yo->createToken('panel')->accessToken->id;
    $ajena = Personas::con(4)->createToken('panel')->accessToken->id;

    $this->withToken($actual->plainTextToken)
        ->postJson('/v1/admin/security/sessions/cerrar-varias', ['ids' => [$a, $b, $actual->accessToken->id, $ajena]])
        ->assertOk()->assertJsonPath('closed', 2);

    expect(DB::table('personal_access_tokens')->whereIn('id', [$a, $b])->count())->toBe(0)
        ->and(DB::table('personal_access_tokens')->where('id', $actual->accessToken->id)->exists())->toBeTrue()
        ->and(DB::table('personal_access_tokens')->where('id', $ajena)->exists())->toBeTrue();
});

it('las reglas del panel traen el plazo máximo de entrega para la Torre', function () {
    Sanctum::actingAs(Personas::con(4));

    Ajustes::guardar(['operacion.tiempo_entrega_max' => 75], null);

    expect($this->getJson('/v1/admin/me/permissions')->assertOk()->json('rules.max_delivery_minutes'))->toBe(75);
});
