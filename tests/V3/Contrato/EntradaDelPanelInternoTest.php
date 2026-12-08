<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;

// Sin prueba que los llamara: se fija qué aceptan antes de extraer la regla a un FormRequest.

function gestorDelPanelCon(array $modulos): User
{
    $area = Area::create([
        'code' => 'ctr_'.substr(md5(implode(',', $modulos)), 0, 8),
        'name' => 'Área de prueba',
        'state' => 1,
    ]);

    $area->guardarPermisos(
        collect($modulos)->mapWithKeys(fn ($m) => [$m => ['view' => true, 'manage' => true]])->all(),
    );

    $u = Personas::con(4, ['area' => $area->code]);

    Sanctum::actingAs($u);

    return $u;
}

test('firmar el acuerdo exige la firma y la ciudad', function () {
    // El documento dice «se firma en la ciudad de ___»: reexpedirlo tiene que dar lo mismo.
    gestorDelPanelCon(['domiciliarios']);

    $this->postJson('/v1/admin/domiciliaries/1/contrato', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['signature', 'city']);
});

test('una ciudad de mas de 120 caracteres se rechaza', function () {
    gestorDelPanelCon(['domiciliarios']);

    $this->postJson('/v1/admin/domiciliaries/1/contrato', [
        'signature' => 'data:image/png;base64,iVBORw0KGgo=',
        'city' => str_repeat('a', 121),
    ])->assertStatus(422)->assertJsonValidationErrors(['city']);
});

test('dar de alta un domiciliario: o una cuenta que existe, o sus datos', function () {
    // Dos caminos (atar una cuenta o crearla): sin ninguno no hay a quién dar de alta.
    gestorDelPanelCon(['domiciliarios']);

    $this->postJson('/v1/admin/domiciliaries', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['name', 'email']);
});

test('con una cuenta que ya existe no se piden sus datos otra vez', function () {
    gestorDelPanelCon(['domiciliarios']);

    $ya = Personas::con(3);

    $this->postJson('/v1/admin/domiciliaries', ['user_id' => $ya->getKey()])
        ->assertJsonMissingPath('errors.name')
        ->assertJsonMissingPath('errors.email');
});

test('un correo que ya tiene cuenta no se puede reusar al crear uno nuevo', function () {
    gestorDelPanelCon(['domiciliarios']);

    $ocupado = Personas::con(1);

    $this->postJson('/v1/admin/domiciliaries', [
        'name' => 'Carlos Mendoza',
        'email' => $ocupado->email,
        'password' => 'unaClaveLarga',
    ])->assertStatus(422)->assertJsonValidationErrors(['email']);
});

test('crear un propietario exige nombre, correo y contrasena', function () {
    gestorDelPanelCon(['propietarios']);

    $this->postJson('/v1/admin/owners', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['name', 'email', 'password']);
});

test('el correo de un propietario tiene que ser unico y parecer un correo', function () {
    gestorDelPanelCon(['propietarios']);

    $this->postJson('/v1/admin/owners', [
        'name' => 'Marta Ruiz', 'email' => 'esto-no-es-un-correo', 'password' => 'secreta123',
    ])->assertStatus(422)->assertJsonValidationErrors(['email']);

    $ocupado = Personas::con(1);

    $this->postJson('/v1/admin/owners', [
        'name' => 'Marta Ruiz', 'email' => $ocupado->email, 'password' => 'secreta123',
    ])->assertStatus(422)->assertJsonValidationErrors(['email']);
});

test('borrar una resena exige saber de cual de los tres catalogos', function () {
    // scope decide la tabla: un valor libre es un borrado sin destino.
    gestorDelPanelCon(['resenas']);

    $this->deleteJson('/v1/admin/reviews', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['scope', 'reviews_id']);

    $this->deleteJson('/v1/admin/reviews', ['scope' => 'inventado', 'reviews_id' => 1])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['scope']);
});

test('el borrado en lote tiene tope de cien', function () {
    // Borrar reseñas no se deshace: un lote sin tope es un borrado masivo a un descuido.
    gestorDelPanelCon(['resenas']);

    $this->deleteJson('/v1/admin/reviews/lote', [
        'scope' => 'business', 'ids' => range(1, 101),
    ])->assertStatus(422)->assertJsonValidationErrors(['ids']);
});

test('el borrado en lote exige al menos una resena', function () {
    gestorDelPanelCon(['resenas']);

    $this->deleteJson('/v1/admin/reviews/lote', ['scope' => 'business', 'ids' => []])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['ids']);
});

test('la ficha de un domiciliario se puede abrir, y no solo en MySQL', function () {
    // El promedio en ruta usaba TIMESTAMPDIFF, de un solo motor: la ficha reventaba fuera de MySQL.
    gestorDelPanelCon(['domiciliarios']);

    $id = Flota::domiId(Personas::con(3));

    $r = $this->getJson("/v1/admin/domiciliaries/{$id}")->assertOk();

    // Sin entregas medibles el promedio es nulo y no cero: cero minutos sería un dato.
    expect($r->json('avg_minutes'))->toBeNull();
});
