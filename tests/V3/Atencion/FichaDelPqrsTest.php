<?php

declare(strict_types=1);

use App\Models\Operacion\Pqrs;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

it('la ficha del PQRS dice con quién hablar y quién es el domiciliario, sin su documento', function () {
    $e = Pedidos::armar();
    $repartidor = (int) DB::table('couriers')->where('user_id', $e->domi->getKey())->value('id');
    $p = Pqrs::create([
        'code' => 'PQRS-2099-00001', 'type' => 'reclamo', 'channel' => 'app', 'priority' => 'media',
        'user_id' => $e->vecino->getKey(), 'business_id' => $e->negocio->id, 'domiciliary_id' => $repartidor,
        'contact_email' => 'luz@ejemplo.co', 'contact_phone' => '3001234567',
        'subject' => 'Llegó roto', 'description' => 'El arroz llegó roto.',
    ]);
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema']));

    $r = $this->getJson("/v1/admin/pqrs/{$p->id}")->assertOk()
        ->assertJsonPath('contact_email', 'luz@ejemplo.co')
        ->assertJsonPath('contact_phone', '3001234567')
        ->assertJsonPath('domiciliary_id', $repartidor)
        ->assertJsonPath('domiciliary_name', $e->domi->name)
        ->assertJsonPath('user_name', $e->vecino->name)
        ->assertJsonPath('business_name', $e->negocio->name);

    expect($r->json())->not->toHaveKey('domiciliary');
});
