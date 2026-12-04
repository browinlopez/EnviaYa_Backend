<?php

use App\Models\Business\BusinessUserAffiliation;
use App\Models\User;
use App\Models\User\UserAddress;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// Un id en el cuerpo es una sugerencia, no una credencial: así se leyeron 21 pedidos ajenos.

function unComprador(): User
{
    return Personas::con(1);
}

function unNegocioAjeno(): int
{
    return (int) Tiendas::crear(['name' => 'La del vecino'])->getKey();
}

function afiliadosDe(int $negocio): array
{
    return DB::table('business_customers')->where('business_id', $negocio)->pluck('user_id')->all();
}

test('un comprador no puede leer los pedidos de una tienda ajena', function () {
    $yo = unComprador();
    $ajeno = unNegocioAjeno();

    Sanctum::actingAs($yo);

    // Antes devolvía la lista con nombre, correo, teléfono y dirección de cada comprador.
    $this->postJson('/v1/orders/business', ['business_id' => $ajeno])
        ->assertStatus(403);
});

test('un comprador no puede ver los ingresos de una tienda ajena', function () {
    $yo = unComprador();

    Sanctum::actingAs($yo);

    $this->postJson('/v1/orders/IncomeBusiness', ['business_id' => unNegocioAjeno()])
        ->assertStatus(403);
});

test('un comprador no puede listar el catalogo de una tienda ajena', function () {
    $yo = unComprador();

    Sanctum::actingAs($yo);

    // El catálogo con precios es información comercial del de al lado.
    $this->postJson('/v1/product/index', ['business_id' => unNegocioAjeno()])
        ->assertStatus(403);
});

test('un comprador no puede cambiarle el nombre ni el NIT a una tienda ajena', function () {
    $yo = unComprador();
    $ajeno = unNegocioAjeno();

    Sanctum::actingAs($yo);

    $this->putJson('/v1/businesses/update', [
        'busines_id' => $ajeno,
        'name' => 'SECUESTRADA',
        'NIT' => '000',
    ])->assertStatus(403);

    expect(DB::table('businesses')->where('id', $ajeno)->value('name'))
        ->toBe('La del vecino');
});

test('un comprador se puede afiliar y desafiliar a sí mismo desde la ficha', function () {
    $yo = unComprador();
    $tienda = unNegocioAjeno();
    Tiendas::direccion($yo);

    Sanctum::actingAs($yo);

    // Es el botón «Afiliar negocio» de la app: hubo un tiempo en que daba 403 a todos.
    $this->postJson('/v1/businesses/affiliations/AfiliationUser', [
        'user_id' => $yo->user_id, 'busines_id' => $tienda,
    ])->assertStatus(201);

    expect(afiliadosDe($tienda))->toBe([$yo->user_id]);

    $this->postJson('/v1/businesses/affiliations/DesafiliationUser', [
        'user_id' => $yo->user_id, 'busines_id' => $tienda,
    ])->assertOk();

    expect(afiliadosDe($tienda))->toBe([]);
});

test('un comprador no puede afiliar ni desafiliar a otra persona en una tienda ajena', function () {
    $yo = unComprador();
    $otro = unComprador();
    $ajeno = unNegocioAjeno();

    BusinessUserAffiliation::create(['user_id' => $otro->user_id, 'busines_id' => $ajeno]);

    Sanctum::actingAs($yo);

    // Sacarle los clientes a la competencia, o meterle gente, sigue cerrado.
    $this->postJson('/v1/businesses/affiliations/DesafiliationUser', [
        'user_id' => $otro->user_id, 'busines_id' => $ajeno,
    ])->assertStatus(403);

    $tercero = unComprador();
    $this->postJson('/v1/businesses/affiliations/AfiliationUser', [
        'user_id' => $tercero->user_id, 'busines_id' => $ajeno,
    ])->assertStatus(403);

    expect(afiliadosDe($ajeno))->toBe([$otro->user_id]);
});

test('un comprador no puede listar los clientes de una tienda ajena', function () {
    $yo = unComprador();

    Sanctum::actingAs($yo);

    $this->postJson('/v1/businesses/affiliations/getAffiliatedUsers', [
        'busines_id' => unNegocioAjeno(),
    ])->assertStatus(403);
});

test('nadie puede leer las direcciones de otra persona', function () {
    $yo = unComprador();
    $otro = unComprador();

    UserAddress::create([
        'user_id' => $otro->user_id, 'address' => 'Calle 12 #65-15',
        'latitude' => 10.9, 'longitude' => -74.8, 'state' => 1,
    ]);

    Sanctum::actingAs($yo);

    // La dirección de la casa, con coordenadas.
    $this->postJson('/v1/users/addresses', ['user_id' => $otro->user_id])
        ->assertStatus(403);
});

test('nadie puede borrar la direccion de otra persona', function () {
    $yo = unComprador();
    $otro = unComprador();

    $id = UserAddress::create(['user_id' => $otro->user_id, 'address' => 'Calle 12 #65-15', 'state' => 1])->id;

    Sanctum::actingAs($yo);

    $this->deleteJson("/v1/users/addresses/{$id}", ['user_id' => $otro->user_id])
        ->assertStatus(403);

    expect((int) DB::table('user_addresses')->where('id', $id)->value('status'))->toBe(1);
});

test('nadie puede desactivar la cuenta de otra persona', function () {
    $yo = unComprador();
    $otro = unComprador();

    Sanctum::actingAs($yo);

    // Con el correo publicado de cualquier tienda se apagaba la plataforma, admins incluidos.
    $this->deleteJson('/v1/users/delete', ['email' => $otro->email])
        ->assertStatus(403);

    expect((bool) User::find($otro->user_id)->state)->toBeTrue();
});

test('cada quien si puede darse de baja', function () {
    $yo = unComprador();

    Sanctum::actingAs($yo);

    // Cerrar la propia cuenta es un derecho, no un ataque.
    $this->deleteJson('/v1/users/delete', ['email' => $yo->email])->assertOk();

    expect((bool) User::find($yo->user_id)->state)->toBeFalse();
});

test('un comprador no puede crear ni borrar categorias de la plataforma', function () {
    $yo = unComprador();

    Sanctum::actingAs($yo);

    // Las categorías ordenan el catálogo de todos los negocios.
    $this->postJson('/v1/categories/create', ['name' => 'Inventada'])
        ->assertStatus(403);

    expect(DB::table('categories')->where('name', 'Inventada')->exists())->toBeFalse();
});

test('un comprador no puede dar de alta un negocio', function () {
    $yo = unComprador();

    Sanctum::actingAs($yo);

    // Afiliar un aliado implica contrato y verificación: lo hace el equipo.
    $this->postJson('/v1/businesses/store', ['name' => 'Mi tienda pirata'])
        ->assertStatus(403);
});

test('un comprador no puede dar de alta domiciliarios', function () {
    $yo = unComprador();

    Sanctum::actingAs($yo);

    $this->postJson('/v1/domiciliaries/createDomiciliary', [
        'name' => 'Falso', 'email' => 'falso@ejemplo.com', 'password' => 'secreto123',
    ])->assertStatus(403);

    expect(User::where('email', 'falso@ejemplo.com')->exists())->toBeFalse();
});
