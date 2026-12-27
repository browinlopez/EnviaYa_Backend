<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Models\Buyer\ResidentialComplex;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

// Lo que conjuntos y tiendas hacen en Aliados y la central tenía que ver o aplicar desde el panel.
beforeEach(function () {
    Queue::fake();
    config(['audit.console' => true]);
});

it('el cambio de torres se ve en su PQRS y se aplica una sola vez, con nota y rastro', function () {
    $c = Conjunto::armar();
    Sanctum::actingAs($c->dueno);
    $solicitud = $this->postJson('/v1/conjunto/perfil/cambio-de-forma', ['towers_count' => 6, 'apartments_per_tower' => 24])
        ->assertCreated()->json('data');
    $pqrs = (int) DB::table('support_requests')->where('code', $solicitud['code'])->value('id');

    Sanctum::actingAs(Personas::con(4));
    $this->getJson("/v1/admin/pqrs/{$pqrs}/cambio-de-forma")->assertOk()
        ->assertJsonPath('data.pide.torres', 6)->assertJsonPath('data.antes.torres', 5)
        ->assertJsonPath('data.applied_at', null);

    $this->postJson("/v1/admin/pqrs/cambios-de-forma/{$solicitud['id']}/aplicar")->assertOk();
    $conjunto = DB::table('residential_complexes')->where('id', $c->id)->first(['towers_count', 'apartments_per_tower']);
    expect((int) $conjunto->towers_count)->toBe(6)->and((int) $conjunto->apartments_per_tower)->toBe(24)
        ->and(DB::table('support_request_notes')->where('support_request_id', $pqrs)->where('note', 'like', 'Cambio aplicado%')->exists())->toBeTrue()
        ->and(DB::table('audit.audits_panel')->where('auditable_type', ResidentialComplex::class)->where('auditable_id', $c->id)
            ->where('event', 'cambio_de_forma')->exists())->toBeTrue();

    $this->getJson("/v1/admin/pqrs/{$pqrs}/cambio-de-forma")->assertJsonPath('data.hoy.torres', 6)
        ->assertJsonPath('data.applied_by_name', fn ($n) => $n !== null);
    $this->postJson("/v1/admin/pqrs/cambios-de-forma/{$solicitud['id']}/aplicar")->assertStatus(409);
});

it('un PQRS que no es cambio de torres responde sin solicitud', function () {
    $pqrs = DB::table('support_requests')->value('id');
    Sanctum::actingAs(Personas::con(4));
    $this->getJson('/v1/admin/pqrs/'.($pqrs ?? 999999).'/cambio-de-forma')->assertOk()->assertJsonPath('data', null);
});

it('el panel ve quién autorizó cada visita del conjunto', function () {
    $c = Conjunto::armar();
    $ana = $c->vecino('3', '301');
    $c->enTurno();
    $id = $this->postJson('/v1/conjunto/porteria/autorizaciones', ['visitor_name' => 'Tía Rosa', 'tower' => 'T3', 'apartment' => '301'])
        ->assertCreated()->json('id');
    Sanctum::actingAs($ana);
    $this->postJson("/v1/porteria/visitas/{$id}/respuesta", ['decision' => 'si'])->assertOk();

    Sanctum::actingAs(Personas::con(4));
    $this->getJson("/v1/admin/complexes/{$c->id}/autorizaciones")->assertOk()
        ->assertJsonPath('data.0.visitor_name', 'Tía Rosa')
        ->assertJsonPath('data.0.state', 'autorizada')
        ->assertJsonPath('data.0.apartment', '301')
        ->assertJsonPath('data.0.answered_by_name', $ana->name);
    $this->getJson('/v1/admin/complexes/999999/autorizaciones')->assertNotFound();
});

it('el fiado de la tienda se ve completo y por páginas, con lo que debe cada cliente', function () {
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 100000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);
    $this->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 20000])->assertOk();
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 7, 'pickup' => true, 'address_id' => null])
        ->assertCreated();
    $debe = (float) DB::table('v_store_credit_balances')->where('user_id', $e->vecino->getKey())->value('balance');

    Sanctum::actingAs(Personas::con(4));
    $this->getJson("/v1/admin/businesses/{$e->negocio->id}/fiado")->assertOk()
        ->assertJsonPath('total', 1)->assertJsonPath('per_page', 25)
        ->assertJsonPath('data.0.name', $e->vecino->name)->assertJsonPath('data.0.balance', fn ($v) => (float) $v === $debe);
    $this->getJson('/v1/admin/businesses/999999/fiado')->assertNotFound();
});

it('el panel ve lo que la tienda configuró en Aliados, sin poder cambiarlo', function () {
    [, $negocio] = Tiendas::conDueno();
    DB::table('chat_quick_replies')->insert(['business_id' => $negocio->id, 'body' => 'Ya va en camino', 'position' => 1, 'is_active' => true]);

    Sanctum::actingAs(Personas::con(4));
    $this->getJson("/v1/admin/tiendas/{$negocio->id}/configuracion")->assertOk()
        ->assertJsonPath('respuestas_rapidas.0.texto', 'Ya va en camino')
        ->assertJsonStructure(['inventario' => ['low_stock_alerts', 'default_min_stock'], 'minimos', 'cargas']);
    $this->putJson("/v1/admin/tiendas/{$negocio->id}/configuracion")->assertStatus(405);
});
