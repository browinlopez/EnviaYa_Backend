<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\V3\Identidad\Personas;

it('la página del perfil responde a quien tiene sesión web', function () {
    // Las vistas de Breeze usan @vite y el manifiesto no se versiona.
    $this->withoutVite();

    $this->actingAs(Personas::con(1), 'web')->get('/profile')->assertOk();
});

it('sin sesión el perfil manda a iniciar sesión', function () {
    $this->get('/profile')->assertRedirect('/login');
});

it('cambiar el correo desde el perfil lo deja sin verificar', function () {
    $persona = Personas::con(1);

    $this->actingAs($persona, 'web')
        ->patch('/profile', ['name' => 'Nombre Nuevo', 'email' => 'v3-perfil-nuevo@vecipaya.test'])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    $fila = DB::table('users')->where('id', $persona->getKey())->first();
    expect($fila->name)->toBe('Nombre Nuevo')
        ->and($fila->email)->toBe('v3-perfil-nuevo@vecipaya.test')
        ->and($fila->email_verified_at)->toBeNull();
});

it('guardar el mismo correo no le quita la verificación', function () {
    $persona = Personas::con(1);

    $this->actingAs($persona, 'web')
        ->patch('/profile', ['name' => 'Otro Nombre', 'email' => $persona->email])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    expect(DB::table('users')->where('id', $persona->getKey())->value('email_verified_at'))->not->toBeNull();
});

it('no deja quedarse con el correo de otra cuenta', function () {
    $persona = Personas::con(1);
    $otra = Personas::con(1);

    $this->actingAs($persona, 'web')
        ->patch('/profile', ['name' => 'Copiona', 'email' => $otra->email])
        ->assertSessionHasErrors('email');

    expect(DB::table('users')->where('id', $persona->getKey())->value('email'))->toBe($persona->email);
});
