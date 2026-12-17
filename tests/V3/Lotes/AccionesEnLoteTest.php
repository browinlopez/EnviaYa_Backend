<?php

declare(strict_types=1);

use App\Models\Area;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;

it('activa y desactiva varios productos en una transacción y dice cuáles no aplicaron', function () {
    $a = (int) Surtido::producto()->getKey();
    $b = (int) Surtido::producto()->getKey();
    $apagado = (int) Surtido::producto()->getKey();
    DB::table('products')->where('id', $apagado)->update(['status' => 0]);
    Sanctum::actingAs(Personas::con(4));

    $r = $this->postJson('/v1/admin/products/estado-lote', ['ids' => [$a, $b, $apagado, 999999999], 'state' => false])
        ->assertOk()->assertJsonPath('applied', 2);

    expect($r->json('applied_ids'))->toEqualCanonicalizing([$a, $b])
        ->and(collect($r->json('failed'))->pluck('id')->all())->toEqualCanonicalizing([$apagado, 999999999])
        ->and(DB::table('products')->whereIn('id', [$a, $b, $apagado])->where('status', 0)->count())->toBe(3);

    $this->postJson('/v1/admin/products/estado-lote', ['ids' => [$a, $b, $apagado], 'state' => true])
        ->assertOk()->assertJsonPath('applied', 3);
});

it('el lote pide estado, ids acotados y permiso de gestión', function () {
    $a = (int) Surtido::producto()->getKey();
    Sanctum::actingAs(Personas::con(4));

    $this->postJson('/v1/admin/products/estado-lote', ['ids' => [$a]])->assertUnprocessable();
    $this->postJson('/v1/admin/products/estado-lote', ['ids' => range(1, 101), 'state' => true])->assertUnprocessable();

    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema', 'nivel' => Area::NIVEL_CONSULTA]));
    $this->postJson('/v1/admin/products/estado-lote', ['ids' => [$a], 'state' => false])->assertForbidden();
    expect(DB::table('products')->where('id', $a)->value('status'))->toBe(1);
});
