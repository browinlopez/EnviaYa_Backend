<?php

declare(strict_types=1);

use App\Events\SosLanzado;
use App\Models\Operacion\SafetyIncident;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// Un SOS llega en vivo a la central y se ve en la Torre hasta que alguien lo atiende.

it('el SOS del domiciliario sale en la Torre con su ubicación y se anuncia por admin.torre', function () {
    Event::fake([SosLanzado::class]);
    $domi = Personas::con(3);

    Sanctum::actingAs($domi);
    $id = $this->postJson('/v1/sos', ['latitude' => 4.61, 'longitude' => -74.08])->assertCreated()->json('id');

    Event::assertDispatched(SosLanzado::class, fn ($ev) => $ev->fila['id'] === $id
        && $ev->broadcastOn()[0]->name === 'private-admin.torre');

    Sanctum::actingAs(Personas::con(4));
    $fila = collect($this->getJson('/v1/admin/torre/sos')->assertOk()->json('data'))->firstWhere('id', $id);

    expect($fila['quien'])->toBe('domiciliario')
        ->and($fila['lat'])->toEqual(4.61)
        ->and($fila['attended_at'])->toBeNull();
});

it('«Atendido» cambia el estado, deja quién y no borra el SOS', function () {
    Event::fake([SosLanzado::class]);
    Sanctum::actingAs(Personas::con(3));
    $id = $this->postJson('/v1/sos', [])->assertCreated()->json('id');

    $central = Personas::con(4);
    Sanctum::actingAs($central);
    $this->postJson("/v1/admin/torre/sos/{$id}/atendido")->assertOk()
        ->assertJsonPath('sos.attended_by', $central->name);

    $i = SafetyIncident::find($id);
    expect($i)->not->toBeNull()
        ->and($i->state)->toBe(SafetyIncident::EN_INVESTIGACION)
        ->and($i->attended_at)->not->toBeNull();
    // Sigue en la lista, marcado como atendido.
    $fila = collect($this->getJson('/v1/admin/torre/sos')->json('data'))->firstWhere('id', $id);
    expect($fila['attended_at'])->not->toBeNull();
});

it('un incidente anotado desde el panel no sale como SOS', function () {
    Sanctum::actingAs(Personas::con(4));
    $id = $this->postJson('/v1/admin/sst/incidentes', [
        'occurred_at' => now()->toIso8601String(), 'type' => 'caida', 'description' => 'Resbaló en la bodega',
    ])->assertCreated()->json('id');

    expect(collect($this->getJson('/v1/admin/torre/sos')->json('data'))->firstWhere('id', $id))->toBeNull();
    $this->postJson("/v1/admin/torre/sos/{$id}/atendido")->assertNotFound();
});
