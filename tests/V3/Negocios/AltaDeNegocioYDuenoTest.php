<?php

declare(strict_types=1);

use App\Http\Resources\Usuario\NegocioVinculadoResource;
use App\Models\Business;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

it('el panel crea un negocio con NIT: nace con su organización, en COP y hora de Bogotá', function () {
    Sanctum::actingAs(Personas::con(4));

    $id = $this->postJson('/v1/admin/businesses', [
        'name' => 'Droguería La Esquina', 'NIT' => '900123456-7', 'razonSocial_DCD' => 'Esquina SAS', 'type' => 2,
    ])->assertCreated()->json('busines_id');

    $fila = DB::table('businesses')->where('id', $id)->first();
    $org = DB::table('organizations')->where('id', $fila->organization_id)->first();

    expect($fila->currency)->toBe('COP')->and($fila->timezone)->toBe('America/Bogota')
        ->and($fila->business_category_id)->toBe(2)
        ->and($org->legal_name)->toBe('Esquina SAS')->and($org->tax_id)->toBe('900123456-7')
        ->and($org->country_id)->toBe(Organization::idDeColombia());

    $this->getJson("/v1/admin/businesses/{$id}")->assertOk()
        ->assertJsonPath('busines_id', $id)->assertJsonPath('NIT', '900123456-7')
        ->assertJsonPath('razonSocial_DCD', 'Esquina SAS')->assertJsonPath('type', 2)
        ->assertJsonPath('state', 1)->assertJsonPath('type_name', 'Farmacia');
});

it('sin NIT la organización toma el nombre del negocio y la API sigue viendo la razón social vacía', function () {
    Sanctum::actingAs(Personas::con(4));

    $r = $this->postJson('/v1/businesses/store', [
        'name' => 'Tienda Don Pepe', 'municipality_id' => DB::table('municipalities')->value('id'), 'type' => 1,
    ])->assertCreated();

    $negocio = Business::find($r->json('business.busines_id'));
    expect($negocio->organization->legal_name)->toBe('Tienda Don Pepe')
        ->and($negocio->organization->tax_id)->toBeNull()
        ->and($r->json('business.NIT'))->toBeNull()
        ->and($r->json('business.razonSocial_DCD'))->toBeNull()
        // Por la app nace apagado y pendiente: lo publica la central al aprobarlo.
        ->and($r->json('business.state'))->toBe(0)->and($r->json('en_revision'))->toBeTrue();

    // Cambiar el nombre arrastra la razón social por defecto; poner NIT y razón los guarda.
    $negocio->update(['name' => 'Tienda Doña Pepa']);
    expect($negocio->fresh()->organization->legal_name)->toBe('Tienda Doña Pepa');

    $negocio->update(['NIT' => '800111222', 'razonSocial_DCD' => 'Pepa SAS']);
    $fresco = $negocio->fresh();
    expect($fresco->NIT)->toBe('800111222')->and($fresco->razonSocial_DCD)->toBe('Pepa SAS')
        ->and(DB::table('organizations')->where('tax_id', '800111222')->count())->toBe(1);
});

it('la forma del negocio es la de MySQL: las 21 claves que congeló la reseña', function () {
    $negocio = Tiendas::crear(['NIT' => '901000111']);

    $claves = collect(Tiendas::congelada('POST /v1/reviews/store'))->keys()
        ->filter(fn ($k) => str_starts_with($k, 'review.business.'))
        ->map(fn ($k) => substr($k, strlen('review.business.')))->values()->all();

    expect(array_keys($negocio->toArray()))->toEqualCanonicalizing($claves)
        ->and($negocio->toArray()['accepting_orders'])->toBeTrue()
        ->and($negocio->toArray()['busines_id'])->toBe((int) $negocio->getKey());
});

it('dos locales con el mismo NIT comparten la organización: el NIT es único por país', function () {
    $a = Tiendas::crear(['NIT' => '900555444', 'razonSocial_DCD' => 'Hermanos SAS']);
    $b = Tiendas::crear(['NIT' => '900555444']);

    expect($b->organization_id)->toBe($a->organization_id)->and($b->razonSocial_DCD)->toBe('Hermanos SAS');

    $b->update(['NIT' => '900555999']);
    expect($b->fresh()->organization_id)->not->toBe($a->organization_id)
        ->and($a->fresh()->NIT)->toBe('900555444');
});

it('vincular un dueño desde el panel le da la membresía owner, el rol 2 y su negocio en el login', function () {
    $negocio = Tiendas::crear();
    Sanctum::actingAs(Personas::con(4));

    $ownerId = $this->postJson('/v1/admin/owners', [
        'name' => 'Dueño Panel', 'email' => 'dueno-panel-v3@vecipaya.test', 'password' => Personas::CLAVE,
        'business_ids' => [$negocio->getKey()],
    ])->assertCreated()->json('owner_id');

    $userId = DB::table('owners')->where('id', $ownerId)->value('user_id');
    expect(DB::table('business_owners')->where(['owner_id' => $ownerId, 'business_id' => $negocio->getKey()])->exists())
        ->toBeTrue()
        ->and(User::find($userId)->rolesV3())->toBe(['business:owner'])
        ->and(User::find($userId)->rol)->toBe(2);

    $login = $this->postJson('/v1/login', ['email' => 'dueno-panel-v3@vecipaya.test', 'password' => Personas::CLAVE])
        ->assertOk()->assertJsonPath('user.rol', 2);
    $suyo = $login->json('user.owner.businesses.0');

    $campos = (new ReflectionClassConstant(NegocioVinculadoResource::class, 'CAMPOS'))->getValue();
    expect(array_keys($suyo))->toEqualCanonicalizing($campos)
        ->and($suyo['busines_id'])->toBe((int) $negocio->getKey())
        ->and(array_keys($suyo['pivot']))->toEqualCanonicalizing(['owner_id', 'busines_id', 'state']);

    $this->getJson('/v1/admin/owners')->assertOk()
        ->assertJsonFragment(['owner_id' => $ownerId, 'business_ids' => [(int) $negocio->getKey()]]);
});

it('el editor del negocio asigna el dueño: pivote, membresía y rol 2, y lo quita al vaciar', function () {
    Sanctum::actingAs(Personas::con(4));
    $negocio = Tiendas::crear();

    // Un propietario que todavía no administra ningún negocio.
    $ownerId = $this->postJson('/v1/admin/owners', [
        'name' => 'Dueño Desde Negocio', 'email' => 'dueno-desde-negocio-v3@vecipaya.test', 'password' => Personas::CLAVE,
    ])->assertCreated()->json('owner_id');
    $userId = (int) DB::table('owners')->where('id', $ownerId)->value('user_id');
    expect(User::find($userId)->rol)->toBeNull();

    // Se asigna desde el editor del negocio (owner_id), no desde el de propietarios.
    $this->putJson("/v1/admin/businesses/{$negocio->getKey()}", ['owner_id' => $ownerId])
        ->assertOk()->assertJsonPath('owner_id', $ownerId);

    expect(DB::table('business_owners')
        ->where(['business_id' => $negocio->getKey(), 'owner_id' => $ownerId, 'status' => 1])->exists())->toBeTrue()
        ->and(User::find($userId)->rol)->toBe(2);

    // Vaciar el dueño quita el pivote y apaga la membresía (deja el rastro).
    $this->putJson("/v1/admin/businesses/{$negocio->getKey()}", ['owner_id' => null])
        ->assertOk()->assertJsonPath('owner_id', null);

    expect(DB::table('business_owners')->where('business_id', $negocio->getKey())->count())->toBe(0)
        ->and(User::find($userId)->rol)->toBeNull();
});

it('guardar el negocio sin enviar owner_id no toca al dueño', function () {
    Sanctum::actingAs(Personas::con(4));
    $negocio = Tiendas::crear();

    $ownerId = $this->postJson('/v1/admin/owners', [
        'name' => 'Dueño Intacto', 'email' => 'dueno-intacto-v3@vecipaya.test', 'password' => Personas::CLAVE,
        'business_ids' => [$negocio->getKey()],
    ])->assertCreated()->json('owner_id');

    // Un guardado que no menciona owner_id deja el vínculo como estaba.
    $this->putJson("/v1/admin/businesses/{$negocio->getKey()}", ['phone' => '3009998877'])
        ->assertOk()->assertJsonPath('owner_id', $ownerId);

    expect(DB::table('business_owners')
        ->where(['business_id' => $negocio->getKey(), 'owner_id' => $ownerId])->exists())->toBeTrue();
});

it('una cuenta de negocio sin tienda queda sin rol, y al quitarle la tienda lo pierde', function () {
    Sanctum::actingAs(Personas::con(4));

    $ownerId = $this->postJson('/v1/admin/owners', [
        'name' => 'Sin Tienda', 'email' => 'sin-tienda-v3@vecipaya.test', 'password' => Personas::CLAVE,
    ])->assertCreated()->json('owner_id');

    $this->postJson('/v1/login', ['email' => 'sin-tienda-v3@vecipaya.test', 'password' => Personas::CLAVE])
        ->assertOk()->assertJsonPath('user.rol', null);

    $negocio = Tiendas::crear();
    $this->putJson("/v1/admin/owners/{$ownerId}", ['business_ids' => [$negocio->getKey()]])->assertOk();
    $userId = DB::table('owners')->where('id', $ownerId)->value('user_id');
    expect(User::find($userId)->rol)->toBe(2);

    $this->putJson("/v1/admin/owners/{$ownerId}", ['business_ids' => []])->assertOk();
    expect(User::find($userId)->rol)->toBeNull()
        ->and(DB::table('business_memberships')->where('user_id', $userId)->value('is_active'))->toBeFalse();
});
