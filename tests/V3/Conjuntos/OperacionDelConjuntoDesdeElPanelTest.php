<?php

declare(strict_types=1);

use App\Models\Area;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;

// La central ve cartelera, paquetes, zonas, celadores y portería del conjunto, con sus reglas.
beforeEach(fn () => Queue::fake());

it('el panel ve la cartelera y los paquetes de un conjunto y retira un comunicado', function () {
    $c = Conjunto::armar();
    Sanctum::actingAs($c->dueno);
    $comunicado = $this->postJson('/v1/conjunto/cartelera', ['title' => 'Asamblea', 'body' => 'El sábado.'])->json('data.id');
    $c->enTurno();
    $this->postJson('/v1/conjunto/paquetes', ['tower' => '1', 'apartment' => '101', 'carrier' => 'Coordinadora'])->assertCreated();

    Sanctum::actingAs(Personas::con(4));
    $this->getJson("/v1/admin/complexes/{$c->id}/cartelera")->assertOk()->assertJsonPath('data.0.id', $comunicado);
    $this->getJson("/v1/admin/complexes/{$c->id}/paquetes?busca=1 101")->assertOk()
        ->assertJsonPath('en_porteria', 1)->assertJsonPath('data.0.carrier', 'Coordinadora');
    $this->postJson("/v1/admin/complexes/{$c->id}/cartelera/{$comunicado}/retirar")->assertOk()
        ->assertJsonPath('data.vigente', false);
    $this->getJson("/v1/admin/complexes/{$c->id}/zonas")->assertOk();
    $this->getJson("/v1/admin/complexes/{$c->id}/zonas/reservas")->assertOk();
    $this->getJson("/v1/admin/complexes/{$c->id}/entradas")->assertOk();
});

it('el panel no retira el comunicado de otro conjunto con el id del suyo', function () {
    $a = Conjunto::armar();
    $b = Conjunto::armar();
    Sanctum::actingAs($a->dueno);
    $comunicado = $this->postJson('/v1/conjunto/cartelera', ['title' => 'A', 'body' => 'Solo A'])->json('data.id');

    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/complexes/{$b->id}/cartelera/{$comunicado}/retirar")->assertNotFound();
    $this->getJson('/v1/admin/complexes/999999/cartelera')->assertNotFound();
});

it('el panel crea un celador, lo desactiva y le pone clave provisional', function () {
    $c = Conjunto::armar();
    Sanctum::actingAs(Personas::con(4));

    $this->postJson("/v1/admin/complexes/{$c->id}/celadores", [
        'name' => 'Pedro Portero', 'email' => 'pedro.portero@ejemplo.test', 'password' => 'Provisional1', 'phone' => '3000000000',
    ])->assertCreated();
    $ficha = collect($this->getJson("/v1/admin/complexes/{$c->id}/celadores")->assertOk()->json('data'))
        ->firstWhere('email', 'pedro.portero@ejemplo.test');
    expect($ficha)->not->toBeNull();

    $this->putJson("/v1/admin/complexes/{$c->id}/celadores/{$ficha['id']}", ['password' => 'OtraClave22'])->assertOk();
    $usuario = DB::table('users')->where('email', 'pedro.portero@ejemplo.test')->first();
    expect(Hash::check('OtraClave22', $usuario->password))->toBeTrue()->and((bool) $usuario->must_change_password)->toBeTrue();
    $this->putJson("/v1/admin/complexes/{$c->id}/celadores/{$ficha['id']}", ['state' => false])->assertOk();
});

it('con el módulo de conjuntos solo en consulta se ve pero no se cambia', function () {
    $c = Conjunto::armar();
    Sanctum::actingAs(Personas::con(4, ['nivel' => Area::NIVEL_CONSULTA]));
    $this->getJson("/v1/admin/complexes/{$c->id}/paquetes")->assertOk();
    $this->postJson("/v1/admin/complexes/{$c->id}/celadores", [])->assertForbidden();

    Sanctum::actingAs(Personas::con(1));
    $this->getJson("/v1/admin/complexes/{$c->id}/paquetes")->assertForbidden();
});

it('el panel ve los turnos del conjunto y el historial de un celador', function () {
    $c = Conjunto::armar();
    $c->enTurno();

    Sanctum::actingAs(Personas::con(4, ['area' => 'asesores_comerciales']));
    $this->getJson("/v1/admin/complexes/{$c->id}/turnos")->assertOk()
        ->assertJsonPath('resumen.abiertos', 1)->assertJsonPath('data.0.user_id', (int) $c->celador->getKey());
    $ficha = DB::table('complex_staff')->where('complex_id', $c->id)->where('user_id', $c->celador->getKey())->value('id');
    $tipos = collect($this->getJson("/v1/admin/complexes/{$c->id}/celadores/{$ficha}/historial")->assertOk()->json('data'))
        ->pluck('tipo');
    expect($tipos)->toContain('turno_inicio');

    // El celador de otro conjunto no se ve con el id de este.
    $otro = Conjunto::armar();
    $this->getJson("/v1/admin/complexes/{$otro->id}/celadores/{$ficha}/historial")->assertNotFound();

    Sanctum::actingAs(Personas::con(4, ['area' => 'impulsadores']));
    $this->getJson("/v1/admin/complexes/{$c->id}/turnos")->assertForbidden();
});
