<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Panel\FechasDelPanel;
use Tests\V3\Ventas\Pedidos;

it('domiciliarios: las entregas fuera del periodo no suman, lo que va en camino sí, y él sigue en la lista', function () {
    $e = Pedidos::armar();
    Flota::entregar($e, Flota::despachado($e), $e->domi);
    Flota::despachado($e);
    Sanctum::actingAs(Personas::con(4));
    $suyo = fn (string $consulta) => collect($this->getJson('/v1/admin/domiciliaries?'.$consulta)->assertOk()->json())
        ->firstWhere('domiciliary_id', Flota::domiId($e->domi));

    $hoy = $suyo(FechasDelPanel::hoy());
    $antes = $suyo('desde=2020-01-01&hasta=2020-01-31');

    expect($hoy['deliveries'])->toBe(1)->and($hoy['earnings'])->toEqual($suyo('')['earnings'])
        ->and($antes)->not->toBeNull()
        ->and($antes['deliveries'])->toBe(0)->and((float) $antes['earnings'])->toBe(0.0)
        ->and($antes['active_deliveries'])->toBe(1);
});

it('liquidaciones: el corte de otro periodo no sale ni suma en el resumen', function () {
    $e = Pedidos::armar();
    $corte = fn (string $desde, string $hasta, int $neto) => (int) DB::table('settlements')->insertGetId([
        'type' => 'business', 'business_id' => $e->negocio->id, 'period_start' => $desde, 'period_end' => $hasta,
        'gross' => $neto, 'net_payable' => $neto,
    ]);
    $hoy = now()->toDateString();
    $nuevo = $corte($hoy, $hoy, 7000);
    $viejo = $corte('2020-01-01', '2020-01-07', 99000000);
    Sanctum::actingAs(Personas::con(4));

    $r = $this->getJson("/v1/admin/settlements?business_id={$e->negocio->id}&".FechasDelPanel::hoy())->assertOk();

    expect(collect($r->json('data'))->pluck('id'))->toContain($nuevo)->not->toContain($viejo)
        ->and($r->json('summary.en_borrador'))->toBeLessThan(99000000)
        ->and($r->json('summary.en_borrador'))->toBeGreaterThanOrEqual(7000);

    $aquel = $this->getJson('/v1/admin/settlements?desde=2020-01-05&hasta=2020-01-05')->assertOk();
    expect(collect($aquel->json('data'))->pluck('id'))->toContain($viejo)->not->toContain($nuevo);
});

it('conversaciones y preórdenes: lo de otro periodo no sale ni cuenta en el resumen', function () {
    $e = Pedidos::armar();
    $vecino = $e->vecino->getKey();
    $chat = fn (string $cuando) => tap((int) DB::table('chats')->insertGetId([
        'type' => 'private', 'business_id' => $e->negocio->id, 'created_at' => $cuando,
    ]), fn ($id) => DB::table('messages')->insert([
        'chat_id' => $id, 'user_id' => $vecino, 'role_id' => 1, 'content' => 'Hola', 'created_at' => $cuando,
    ]));
    $nuevo = $chat(now()->toDateTimeString());
    $viejo = $chat(FechasDelPanel::FUERA);
    $preorden = fn (int $enChat, string $cuando) => (int) DB::table('preorders')->insertGetId([
        'chat_id' => $enChat, 'business_id' => $e->negocio->id, 'buyer_user_id' => $vecino, 'created_by' => $vecino,
        'origin' => 'cliente', 'status' => 'pending', 'created_at' => $cuando,
    ]);
    $preNueva = $preorden($nuevo, now()->toDateTimeString());
    $preVieja = $preorden($viejo, FechasDelPanel::FUERA);
    Sanctum::actingAs(Personas::con(4));

    $chats = collect($this->getJson('/v1/admin/chats?'.FechasDelPanel::hoy())->assertOk()->json())->pluck('chat_id');
    expect($chats)->toContain($nuevo)->not->toContain($viejo);

    $hoy = $this->getJson('/v1/admin/preordenes/resumen?days=90&'.FechasDelPanel::hoy())->assertOk();
    $aquel = $this->getJson('/v1/admin/preordenes/resumen?desde=2020-01-15&hasta=2020-01-15')->assertOk();
    expect(collect($hoy->json('recientes'))->pluck('id'))->toContain($preNueva)->not->toContain($preVieja)
        ->and($aquel->json('creadas'))->toBe(1)
        ->and(collect($aquel->json('recientes'))->pluck('id')->all())->toBe([$preVieja]);
});
