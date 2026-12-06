<?php

use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// Se fija la ENTRADA de cada endpoint: obligatorios, ids que no existen y la forma del error.
function sesionDeEntradaDelChat(int $rol = 1): User
{
    $u = Personas::con($rol);
    Sanctum::actingAs($u);

    return $u;
}

function repartidorConCorreo(string $correo): User
{
    $u = Personas::con(3);
    $u->forceFill(['email' => $correo])->save();

    return $u->fresh();
}

// Con `chat_id` se exige que exista; sin él, las dos personas: se busca por la pareja.
test('pedir los mensajes tiene DOS entradas, no una', function () {
    sesionDeEntradaDelChat();

    $this->postJson('/v1/chats/messages', ['chat_id' => 999999])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['chat_id']);

    // La persona propia ya no hace falta: sale de la sesión (`sesion:cuenta`).
    $this->postJson('/v1/chats/messages', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['recipient_id'])
        ->assertJsonMissingValidationErrors(['user_id']);
});

test('listar los chats sin decir de quién trae los de la sesión', function () {
    sesionDeEntradaDelChat();

    $this->postJson('/v1/chats/user-chats', [])->assertOk();
});

// `array` y no `string`: lo que se manda es el estado del mensaje, no su texto.
test('marcar un mensaje exige el mensaje y un contenido en arreglo', function () {
    sesionDeEntradaDelChat();

    $this->postJson('/v1/chats/updateMessage', ['message_id' => 999999, 'content' => 'leido'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['message_id', 'content']);
});

// El negocio sale de la sesión: sin uno propio falta el campo, con uno ajeno es 403.
test('listar los domiciliarios de un negocio exige el negocio', function () {
    sesionDeEntradaDelChat(1);

    $this->getJson('/v1/domiciliaries/listDomiciliariesByBusiness')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['busines_id']);

    sesionDeEntradaDelChat(2);
    $this->getJson('/v1/domiciliaries/listDomiciliariesByBusiness')->assertOk();
    $this->getJson('/v1/domiciliaries/listDomiciliariesByBusiness?busines_id=999999')->assertForbidden();
});

test('ver un domiciliario exige uno que exista', function () {
    sesionDeEntradaDelChat(2);

    $this->postJson('/v1/domiciliaries/showDomiciliary', ['domiciliary_id' => 999999])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['domiciliary_id']);
});

// El panel guarda la ficha sin tocar el correo: el `unique` tiene que ignorar la propia fila.
test('corregir un domiciliario no choca contra su propio correo', function () {
    sesionDeEntradaDelChat(2);

    $suyo = repartidorConCorreo('repartidor@ejemplo.com');

    $this->postJson('/v1/domiciliaries/updateDomiciliary', [
        'user_id' => $suyo->user_id,
        'email' => 'repartidor@ejemplo.com',
        'phone' => '3001234567',
    ])->assertJsonMissingPath('errors.email');
});

test('pero el correo de OTRA cuenta si choca', function () {
    sesionDeEntradaDelChat(2);

    $suyo = repartidorConCorreo('repartidor@ejemplo.com');
    $otro = Personas::con(1);

    $this->postJson('/v1/domiciliaries/updateDomiciliary', [
        'user_id' => $suyo->user_id,
        'email' => $otro->email,
    ])->assertStatus(422)->assertJsonValidationErrors(['email']);
});

test('afiliar y marcar favorito exigen persona y negocio que existan', function () {
    sesionDeEntradaDelChat();

    $this->postJson('/v1/businesses/affiliations/toggleBusinesses', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['user_id', 'busines_id']);
    $this->postJson('/v1/favorites/toggle', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['busines_id']);

    // Un número que no es el suyo se corta antes de validar: no es su negocio ni su cuenta.
    $this->postJson('/v1/businesses/affiliations/toggleBusinesses', ['user_id' => 999999, 'busines_id' => 999999])
        ->assertForbidden();
    $this->postJson('/v1/favorites/toggle', ['user_id' => 999999, 'busines_id' => 999999])
        ->assertForbidden();
    $this->postJson('/v1/favorites/toggle', ['busines_id' => 999999])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['busines_id']);
});

test('cambiar la contrasena exige la actual y una nueva confirmada', function () {
    sesionDeEntradaDelChat();

    $this->putJson('/v1/users/password', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['current_password', 'password']);
});

// `confirmed` existe para que un error de dedo no deje a alguien fuera de su propia cuenta.
test('una contrasena nueva sin confirmar no pasa', function () {
    sesionDeEntradaDelChat();

    $this->putJson('/v1/users/password', [
        'current_password' => 'loquesea',
        'password' => 'unaClaveLarga123',
    ])->assertStatus(422)->assertJsonValidationErrors(['password']);
});

test('una contrasena de menos de ocho caracteres no pasa', function () {
    sesionDeEntradaDelChat();

    $this->putJson('/v1/users/password', [
        'current_password' => 'loquesea',
        'password' => 'corta',
        'password_confirmation' => 'corta',
    ])->assertStatus(422)->assertJsonValidationErrors(['password']);
});

test('los mas vendidos y el esquema exigen un negocio que exista', function () {
    sesionDeEntradaDelChat(2);

    // Un negocio que no es suyo se corta antes de validar.
    $this->postJson('/v1/product/topProductsBusiness', ['business_id' => 999999])->assertForbidden();

    $this->getJson('/v1/product/schema?business_id=999999')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['business_id']);
});

// Sin tope, un `limit=100000` recorre el catálogo entero para pintar una lista que nadie lee.
test('el tope de los mas vendidos no se puede pedir sin limite', function () {
    sesionDeEntradaDelChat(2);

    $this->postJson('/v1/product/topProductsBusiness', ['limit' => 100000])
        ->assertStatus(422)->assertJsonValidationErrors(['limit']);
});
