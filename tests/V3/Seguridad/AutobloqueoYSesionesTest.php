<?php

// Lo que el panel ya impide, la API tiene que impedirlo también: el panel no es la única puerta.

use App\Models\Area;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

test('un administrador no puede bloquear su propia cuenta', function () {
    $yo = Personas::con(4, ['area' => 'sistema', 'nivel' => Area::NIVEL_GESTOR]);
    Sanctum::actingAs($yo);

    $this->putJson("/v1/admin/users/{$yo->user_id}", ['state' => false])
        ->assertStatus(422)->assertJsonPath('message', 'No puedes bloquear tu propia cuenta.');

    expect((int) DB::table('users')->where('id', $yo->user_id)->value('status'))->toBe(1);
});

test('a otra persona sí la puede bloquear', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema', 'nivel' => Area::NIVEL_GESTOR]));
    $otro = Personas::con(1);

    $this->putJson("/v1/admin/users/{$otro->user_id}", ['state' => false])->assertOk();

    expect((int) DB::table('users')->where('id', $otro->user_id)->value('status'))->toBe(0);
});

test('nadie puede desactivar su propia área, pero sí otra', function () {
    $yo = Personas::con(4, ['area' => 'comercial', 'nivel' => Area::NIVEL_GESTOR]);
    Area::find($yo->area_id)->guardarPermisos(['areas' => ['view' => true, 'manage' => true]]);
    Sanctum::actingAs($yo);

    $this->putJson("/v1/admin/areas/{$yo->area_id}", ['state' => false])->assertStatus(422);
    expect((int) DB::table('areas')->where('id', $yo->area_id)->value('status'))->toBe(1);

    $otra = (int) DB::table('areas')->where('code', 'calidad')->value('id');
    $this->putJson("/v1/admin/areas/{$otra}", ['state' => false])->assertOk();
    expect((int) DB::table('areas')->where('id', $otra)->value('status'))->toBe(0);
});

test('apagar un propietario le cierra las sesiones abiertas', function () {
    $negocio = Tiendas::crear();
    Sanctum::actingAs(Personas::con(4));

    $ownerId = $this->postJson('/v1/admin/owners', [
        'name' => 'Dueño Sesiones', 'email' => 'dueno-sesiones@vecipaya.test', 'password' => Personas::CLAVE,
        'business_ids' => [$negocio->getKey()],
    ])->assertCreated()->json('owner_id');
    $userId = (int) DB::table('owners')->where('id', $ownerId)->value('user_id');
    User::find($userId)->createToken('app');

    $this->putJson("/v1/admin/owners/{$ownerId}", ['state' => false])->assertOk();

    expect(DB::table('personal_access_tokens')->where('tokenable_id', $userId)->count())->toBe(0);
});
