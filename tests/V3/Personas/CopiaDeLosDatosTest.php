<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\User;
use App\Services\Identidad\CopiaDeLosDatos;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Ley 1581: quien lo pide recibe lo que guardamos de él, y queda registrado quién se lo bajó.

it('la copia trae su cuenta, sus pedidos con la plata y sus casos, sin la contraseña', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Flota::entregar($e, $id, $e->domi);
    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/ayuda', ['type' => 'queja', 'subject' => 'Llegó tarde', 'description' => 'Tardó una hora.'])->assertCreated();

    $copia = app(CopiaDeLosDatos::class)->de($e->vecino->getKey());
    $por = collect($copia['secciones'])->keyBy('titulo');

    expect($copia['nombre'])->toBe($e->vecino->name)
        ->and(collect($por['Tu cuenta']['filas'])->firstWhere(0, 'Correo')[1])->toBe($e->vecino->email)
        ->and($por['Pedidos']['filas'][0][0])->toBe('#'.$id)
        ->and($por['Pedidos']['filas'][0][3])->toBe('Entregado')
        ->and($por['Pedidos']['filas'][0][8])->toBe((float) DB::table('sales')->where('id', $id)->value('total'))
        ->and($por['Casos de soporte']['filas'][0][2])->toBe('Llegó tarde')
        ->and(json_encode($copia))->not->toContain((string) DB::table('users')->where('id', $e->vecino->getKey())->value('password'));
    // Lo que la persona no tiene no sale como tabla vacía.
    expect($por->has('Como domiciliario'))->toBeFalse();
});

it('el panel la descarga en Excel y deja el rastro en Auditoría', function () {
    config(['audit.console' => true]);
    $vecino = Personas::con(1);
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema']));

    $r = $this->get("/v1/admin/users/{$vecino->getKey()}/copia-de-datos")->assertOk();
    expect($r->headers->get('content-disposition'))->toContain('datos-de-la-cuenta-'.$vecino->getKey().'.xlsx');

    $rastro = DB::table('audit.audits_panel')->where('auditable_type', User::class)
        ->where('auditable_id', $vecino->getKey())->where('event', 'copia_de_datos')->first();
    expect($rastro)->not->toBeNull();

    $this->getJson('/v1/admin/users/999999/copia-de-datos')->assertNotFound();
});

it('quien solo consulta usuarios no puede bajar los datos de nadie', function () {
    $vecino = Personas::con(1);
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema', 'nivel' => Area::NIVEL_CONSULTA]));

    $this->getJson("/v1/admin/users/{$vecino->getKey()}/copia-de-datos")->assertForbidden();
});
