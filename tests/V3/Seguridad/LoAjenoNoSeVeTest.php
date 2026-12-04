<?php

declare(strict_types=1);

use App\Services\Negocios\DuenosDelNegocio;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

// La comisión se mira con valor: la forma congelada deja la clave en nulo.
function conValorEnAlgunNivel(mixed $datos, array $claves): bool
{
    foreach (is_array($datos) ? $datos : [] as $k => $v) {
        if ((in_array($k, $claves, true) && $v !== null) || conValorEnAlgunNivel($v, $claves)) {
            return true;
        }
    }

    return false;
}

it('las ventas de mis negocios nunca traen el negocio de otro dueño, ni con su X-Negocio', function () {
    $e = Pedidos::armar();
    $drogueria = Tiendas::crear();
    app(DuenosDelNegocio::class)->vincular((int) $e->dueno->getKey(), (int) $drogueria->id);
    $enfrente = Pedidos::armar();
    Flota::entregar($enfrente, Flota::despachado($enfrente), $enfrente->domi);
    Sanctum::actingAs($e->dueno);

    $r = $this->getJson('/v1/negocio/mis-negocios/ventas')->assertOk();
    $suyos = collect($r->json('negocios'))->pluck('busines_id')->all();
    expect($suyos)->not->toContain($enfrente->negocio->id)->and(count($suyos))->toBe(2);

    $this->getJson('/v1/negocio/mis-negocios/ventas', ['X-Negocio' => (string) $enfrente->negocio->id])->assertForbidden();
    $this->getJson('/v1/negocio/mis-negocios/ventas', ['X-Negocio' => (string) $drogueria->id])->assertOk()
        ->assertJsonCount(2, 'negocios');

    Sanctum::actingAs($e->vecino);
    $this->getJson('/v1/negocio/mis-negocios/ventas')->assertForbidden();
});

it('el catálogo público no expone los datos personales del propietario', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    DB::table('owners')->where('user_id', $dueno->getKey())->update([
        'document_number' => '1043663123', 'birth_date' => '1990-05-14', 'contact_secondary' => '3009998877',
        'notes' => 'Nota interna del equipo comercial',
    ]);

    $crudo = $this->getJson('/v1/top-businesses-free')->assertOk()->getContent();

    foreach (['1043663123', '3009998877', '1990-05-14', 'Nota interna', 'document_number', 'birth', 'contact_secondary', $dueno->email] as $dato) {
        expect($crudo)->not->toContain($dato);
    }
});

it('la foto de la entrega no se cuelga en el pedido de otro domiciliario: 404', function () {
    Storage::fake('local');
    Storage::fake('public');
    $e = Pedidos::armar();
    $ajeno = Pedidos::armar();
    $id = Flota::despachado($ajeno);
    $foto = UploadedFile::fake()->image('entrega.jpg', 400, 400);

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/orders/{$id}/evidencia", ['foto' => $foto])->assertNotFound();
    $this->getJson("/v1/domiciliaries/orders/{$id}/evidencia")->assertNotFound();

    Sanctum::actingAs($ajeno->vecino);
    expect($this->postJson("/v1/domiciliaries/orders/{$id}/evidencia", ['foto' => $foto])->status())->toBeIn([403, 404]);

    expect(DB::table('media_files')->where('entity_id', $id)->count())->toBe(0);
});

it('la foto de la entrega tiene que ser imagen y de 4 MB o menos', function () {
    Storage::fake('local');
    Storage::fake('public');
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Flota::como($e->domi);

    $this->postJson("/v1/domiciliaries/orders/{$id}/evidencia", ['foto' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')])
        ->assertStatus(422);
    $this->postJson("/v1/domiciliaries/orders/{$id}/evidencia", ['foto' => UploadedFile::fake()->image('grande.jpg')->size(5000)])
        ->assertStatus(422);
    $this->getJson("/v1/domiciliaries/orders/{$id}/evidencia")->assertOk();
});

it('el domiciliario ve lo que hay por tomar sin los datos del comprador; lo suyo sí, y nunca su comisión', function () {
    $e = Pedidos::armar();
    $porTomar = Flota::aceptado($e);
    $mio = Flota::despachado($e);
    $recoge = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $recoge, 2)->assertOk();
    Flota::como($e->domi);

    $r = $this->getJson('/v1/domiciliaries/pedidos')->assertOk();
    $pedidos = collect($r->json('orders'))->keyBy('order_id');

    expect($pedidos->keys()->all())->toContain($porTomar, $mio)->not->toContain($recoge)
        ->and($pedidos[$porTomar]['buyer'])->toBeNull()
        ->and($pedidos[$porTomar]['delivery_address'])->toBeNull()
        ->and($pedidos[$mio]['buyer'])->not->toBeNull()
        ->and(conValorEnAlgunNivel($r->json(), ['domiciliary_fee', 'courier_fee']))->toBeFalse();
});
