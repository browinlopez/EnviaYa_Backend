<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

it('el vecino radica una PQRS de su pedido: vocabulario en inglés en la V3 y en español en la API', function () {
    $e = Pedidos::armar();
    $pedido = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');

    Sanctum::actingAs($e->vecino);
    $codigo = $this->postJson('/v1/ayuda', [
        'type' => 'reclamo', 'subject' => 'Llegó incompleto', 'description' => 'Faltó el arroz', 'order_id' => $pedido,
    ])->assertCreated()->json('code');

    $fila = DB::table('support_requests')->where('code', $codigo)->first();
    expect($codigo)->toStartWith('PQRS-'.now()->year.'-')
        ->and($fila->type)->toBe('claim')->and($fila->channel)->toBe('app')->and($fila->priority)->toBe('high')
        ->and($fila->sale_id)->toBe($pedido)->and($fila->business_id)->toBe($e->negocio->id)->and($fila->status)->toBe(0);

    $this->getJson('/v1/ayuda')->assertOk()->assertJsonPath('data.0.code', $codigo)
        ->assertJsonPath('data.0.type', 'reclamo')->assertJsonPath('data.0.state', 0);

    // El pedido de otro no se cuelga de un reclamo.
    Sanctum::actingAs(Personas::con(1));
    $this->postJson('/v1/ayuda', [
        'type' => 'queja', 'subject' => 'x', 'description' => 'y', 'order_id' => $pedido,
    ])->assertForbidden();
});

it('el panel lista, abre, anota y resuelve la PQRS', function () {
    Sanctum::actingAs($agente = Personas::con(4));
    $id = (int) $this->postJson('/v1/admin/pqrs', [
        'type' => 'peticion', 'channel' => 'llamada', 'priority' => 'baja',
        'subject' => 'Cambio de correo', 'description' => 'Pide cambiarlo',
    ])->assertCreated()->json('id');
    $fila = DB::table('support_requests')->where('id', $id)->first();
    expect($fila->type)->toBe('request')->and($fila->channel)->toBe('phone_call')->and($fila->priority)->toBe('low');

    $lista = collect($this->getJson('/v1/admin/pqrs?type=peticion&state=0')->assertOk()->json('data'))->firstWhere('id', $id);
    expect($lista)->toMatchArray(['type' => 'peticion', 'channel' => 'llamada', 'priority' => 'baja', 'state' => 0, 'overdue' => false]);

    $this->postJson("/v1/admin/pqrs/{$id}/notes", ['note' => 'Llamé y no contestó', 'is_internal' => true])->assertCreated();
    $this->putJson("/v1/admin/pqrs/{$id}", ['state' => 2])->assertUnprocessable();
    $this->putJson("/v1/admin/pqrs/{$id}", ['state' => 2, 'resolution' => 'Cambiado', 'priority' => 'alta'])->assertOk();

    $this->getJson("/v1/admin/pqrs/{$id}")->assertOk()
        ->assertJsonPath('state', 2)->assertJsonPath('priority', 'alta')
        ->assertJsonPath('notes.0.pqrs_id', $id)->assertJsonPath('notes.0.note', 'Llamé y no contestó')
        ->assertJsonPath('notes.0.author.name', $agente->name);
    expect(DB::table('support_requests')->where('id', $id)->value('resolved_at'))->not->toBeNull();

    // Un vecino no entra al panel de PQRS.
    Sanctum::actingAs(Personas::con(1));
    $this->getJson('/v1/admin/pqrs')->assertForbidden();
});

it('la solicitud de la web y el fallo de la app llegan al panel', function () {
    $this->postJson('/v1/solicitudes-free', [
        'contacto' => 'tienda@correo.test', 'motivo' => 'Tengo un comercio', 'consentimiento' => true, 'mensaje' => 'Quiero vender',
    ])->assertCreated();
    $this->postJson('/v1/solicitudes-free', ['contacto' => '3001234567', 'tipo' => 'conjunto', 'consentimiento' => true])
        ->assertCreated();
    expect(DB::table('landing_requests')->orderByDesc('id')->limit(2)->pluck('type')->all())->toBe(['residential_complex', 'business']);

    $this->postJson('/v1/app/errores', [
        'mensaje' => 'TypeError: x is undefined', 'traza' => 'at Pantalla', 'pantalla' => 'Carrito',
        'plataforma' => 'android', 'app_version' => '1.2.3',
    ])->assertOk();
    $fallo = DB::table('client_errors')->where('screen', 'Carrito')->first();
    expect($fallo->message)->toBe('TypeError: x is undefined')->and($fallo->stack_trace)->toBe('at Pantalla');

    Sanctum::actingAs(Personas::con(4));
    $comercio = $this->getJson('/v1/admin/solicitudes?type=comercio')->assertOk();
    expect(collect($comercio->json('data'))->pluck('type')->unique()->all())->toBe(['comercio'])
        ->and($comercio->json('data.0.state'))->toBe(0)
        ->and($comercio->json('summary.por_tipo.conjunto'))->toBeGreaterThanOrEqual(1);

    $id = (int) $comercio->json('data.0.id');
    $this->putJson("/v1/admin/solicitudes/{$id}", ['state' => 3])->assertUnprocessable();
    $this->putJson("/v1/admin/solicitudes/{$id}", ['state' => 2])->assertOk();
    $this->getJson("/v1/admin/solicitudes/{$id}")->assertOk()->assertJsonPath('state', 2)->assertJsonPath('type', 'comercio');

    $this->getJson('/v1/admin/fallos?search=Carrito')->assertOk()
        ->assertJsonPath('data.0.pantalla', 'Carrito')->assertJsonPath('data.0.mensaje', 'TypeError: x is undefined');
    expect(collect($this->getJson('/v1/admin/fallos/resumen')->assertOk()->json('grupos'))->firstWhere('pantalla', 'Carrito'))
        ->not->toBeNull();
});

it('el panel de reseñas lee las tres clases desde la V3 con los nombres de antes', function () {
    $e = Pedidos::armar();
    $comprador = DB::table('buyers')->where('user_id', $e->vecino->getKey())->value('id');
    $courier = DB::table('couriers')->where('user_id', $e->domi->getKey())->value('id');
    DB::table('business_reviews')->insert(['business_id' => $e->negocio->id, 'buyer_id' => $comprador, 'qualification' => 2, 'comment' => 'Tarde']);
    DB::table('courier_reviews')->insert(['courier_id' => $courier, 'buyer_id' => $comprador, 'qualification' => 5]);
    $deUsuario = DB::table('user_reviews')->insertGetId(['user_id' => $e->vecino->getKey(), 'courier_id' => $courier, 'qualification' => 4, 'status' => 1]);

    Sanctum::actingAs(Personas::con(4));
    $this->getJson('/v1/admin/reviews?scope=business&business_id='.$e->negocio->id)->assertOk()
        ->assertJsonPath('data.0.target_name', $e->negocio->name)->assertJsonPath('data.0.author_name', $e->vecino->name)
        ->assertJsonPath('summary.negativas', 1);
    $this->getJson('/v1/admin/reviews?scope=domiciliary&search='.urlencode($e->vecino->name))->assertOk()
        ->assertJsonPath('data.0.target_id', $courier)->assertJsonPath('data.0.target_name', $e->domi->name);
    $this->getJson('/v1/admin/reviews?scope=user&business_id='.$e->vecino->getKey())->assertOk()
        ->assertJsonPath('data.0.reviews_id', $deUsuario)->assertJsonPath('data.0.author_name', $e->domi->name)
        ->assertJsonPath('data.0.created_at', null);

    $this->deleteJson('/v1/admin/reviews', ['scope' => 'user', 'reviews_id' => $deUsuario])->assertOk();
    expect(DB::table('user_reviews')->where('id', $deUsuario)->exists())->toBeFalse();
});
