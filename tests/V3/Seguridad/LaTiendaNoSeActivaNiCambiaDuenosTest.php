<?php

declare(strict_types=1);

use App\Models\Business;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Negocios\Tiendas;

// Dar de baja la tienda o cambiar sus dueños es del panel de VeciPa'Ya, no de la tienda.
it('la tienda dada de baja no se reactiva sola desde su sesión', function () {
    [$dueno, $tienda] = Tiendas::conDueno(['name' => 'Tienda de Baja V3']);
    Business::findOrFail($tienda->getKey())->update(['state' => false]);

    Sanctum::actingAs($dueno->fresh());
    $this->putJson('/v1/businesses/update', ['busines_id' => $tienda->getKey(), 'state' => true])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['state' => 'VeciPa\'Ya']);

    expect((bool) Business::find($tienda->getKey())->state)->toBeFalse();
});

it('la tienda no cambia ni quita a sus dueños desde su sesión', function () {
    [$dueno, $tienda] = Tiendas::conDueno(['name' => 'Tienda con Dueño V3']);
    [$otro] = Tiendas::conDueno(['name' => 'Otra Tienda V3']);
    $antes = DB::table('business_owners')->where('business_id', $tienda->getKey())->pluck('owner_id')->all();
    $otroOwner = DB::table('owners')->where('user_id', $otro->getKey())->value('id');

    Sanctum::actingAs($dueno->fresh());
    $this->putJson('/v1/businesses/update', ['busines_id' => $tienda->getKey(), 'owner_ids' => [$otroOwner]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['owner_ids']);

    expect(DB::table('business_owners')->where('business_id', $tienda->getKey())->pluck('owner_id')->all())
        ->toBe($antes);
});

it('los datos de la ficha se siguen corrigiendo', function () {
    [$dueno, $tienda] = Tiendas::conDueno(['name' => 'Tienda Vieja V3']);

    Sanctum::actingAs($dueno->fresh());
    $this->putJson('/v1/businesses/update', ['busines_id' => $tienda->getKey(), 'name' => 'Tienda Nueva V3'])
        ->assertOk()
        ->assertJsonPath('business.name', 'Tienda Nueva V3');
});
