<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Panel\FechasDelPanel;
use Tests\V3\Ventas\Pedidos;

it('PQRS: el caso de otra fecha no sale en la lista, pero sí cuenta como pendiente', function () {
    Sanctum::actingAs(Personas::con(4));
    $radicar = fn () => (int) $this->postJson('/v1/admin/pqrs', [
        'type' => 'peticion', 'channel' => 'llamada', 'priority' => 'baja', 'subject' => 'x', 'description' => 'y',
    ])->assertCreated()->json('id');
    $nuevo = $radicar();
    $viejo = $radicar();
    DB::table('support_requests')->where('id', $viejo)->update(['created_at' => FechasDelPanel::FUERA]);

    $r = $this->getJson('/v1/admin/pqrs?'.FechasDelPanel::hoy())->assertOk();
    $abiertos = collect($r->json('data'))->where('state', 0);

    $todos = DB::table('support_requests')->where('status', 0)->count();

    expect($abiertos->pluck('id'))->toContain($nuevo)->not->toContain($viejo)
        ->and($r->json('summary.abiertos'))->toBe($todos)
        ->and($r->json('summary.sin_asignar'))->toBeGreaterThanOrEqual(2);
});

it('solicitudes: la de otra fecha no sale ni cuenta como recibida, pero sí como pendiente', function () {
    $solicitud = fn (string $cuando) => (int) DB::table('landing_requests')->insertGetId([
        'code' => 'SOL-'.uniqid(), 'type' => 'business', 'name' => 'Tienda', 'contact' => '301 555 0009',
        'status' => 0, 'accepted_at' => now(), 'created_at' => $cuando, 'updated_at' => $cuando,
    ]);
    $nueva = $solicitud(now()->toDateTimeString());
    $vieja = $solicitud(FechasDelPanel::FUERA);
    Sanctum::actingAs(Personas::con(4));

    $r = $this->getJson('/v1/admin/solicitudes?'.FechasDelPanel::hoy())->assertOk();
    $filas = collect($r->json('data'));

    expect($filas->pluck('id'))->toContain($nueva)->not->toContain($vieja)
        ->and($r->json('summary.nuevas'))->toBe(DB::table('landing_requests')->where('status', 0)->count())
        ->and($r->json('summary.mes'))->toBe($filas->count());
});

it('incidentes: el que pasó en otra fecha no sale ni suma días de incapacidad', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs(Personas::con(4));
    $reportar = fn (string $cuando, int $dias) => (int) $this->postJson('/v1/admin/sst/incidentes', [
        'domiciliary_id' => Flota::domiId($e->domi), 'occurred_at' => $cuando, 'days_off' => $dias,
        'type' => 'robo', 'severity' => 'grave', 'description' => 'Le quitaron la moto',
    ])->assertCreated()->json('id');
    $nuevo = $reportar(now()->toDateTimeString(), 2);
    $viejo = $reportar(FechasDelPanel::FUERA, 30);

    $r = $this->getJson('/v1/admin/sst/incidentes?'.FechasDelPanel::hoy())->assertOk();
    $filas = collect($r->json('data'));

    expect($filas->pluck('id'))->toContain($nuevo)->not->toContain($viejo)
        ->and($r->json('summary.dias_incapacidad_anio'))->toBe((int) $filas->sum('days_off'))
        ->and($r->json('summary.graves_anio'))->toBe($filas->count());
});

it('reseñas: la escrita en otra fecha no sale ni cuenta en el resumen', function () {
    $e = Pedidos::armar();
    $comprador = DB::table('buyers')->where('user_id', $e->vecino->getKey())->value('id');
    $resena = fn (string $cuando) => (int) DB::table('business_reviews')->insertGetId([
        'business_id' => $e->negocio->id, 'buyer_id' => $comprador, 'qualification' => 2, 'comment' => 'Tarde',
        'created_at' => $cuando,
    ]);
    $nueva = $resena(now()->toDateTimeString());
    $vieja = $resena(FechasDelPanel::FUERA);
    Sanctum::actingAs(Personas::con(4));

    $r = $this->getJson("/v1/admin/reviews?scope=business&business_id={$e->negocio->id}&page=1&".FechasDelPanel::hoy())
        ->assertOk();

    expect(collect($r->json('data'))->pluck('reviews_id'))->toContain($nueva)->not->toContain($vieja)
        ->and($r->json('summary.total'))->toBe(1);
});

it('fallos: el de otra fecha no sale en la lista ni en el resumen, y `days` sigue sirviendo', function () {
    $fallo = fn (string $cuando) => (int) DB::table('client_errors')->insertGetId([
        'platform' => 'android', 'app_version' => '9.9.9', 'screen' => 'Carrito', 'message' => 'Fallo del rango',
        'stack_trace' => 'at Carrito', 'created_at' => $cuando,
    ]);
    $nuevo = $fallo(now()->toDateTimeString());
    $viejo = $fallo(FechasDelPanel::FUERA);
    Sanctum::actingAs(Personas::con(4));

    $lista = collect($this->getJson('/v1/admin/fallos?app_version=9.9.9&'.FechasDelPanel::hoy())->assertOk()->json('data'));
    expect($lista->pluck('id'))->toContain($nuevo)->not->toContain($viejo);

    $resumen = $this->getJson('/v1/admin/fallos/resumen?'.FechasDelPanel::hoy())->assertOk();
    expect(collect($resumen->json('grupos'))->firstWhere('mensaje', 'Fallo del rango')['veces'])->toBe(1);

    $aquel = $this->getJson('/v1/admin/fallos/resumen?desde=2020-01-15&hasta=2020-01-15')->assertOk();
    expect(collect($aquel->json('por_version'))->firstWhere('app_version', '9.9.9')['veces'])->toBe(1);

    $semana = $this->getJson('/v1/admin/fallos/resumen?days=7')->assertOk();
    expect(collect($semana->json('por_version'))->firstWhere('app_version', '9.9.9')['veces'])->toBe(1);
});

it('auditoría: el cambio de otra fecha no sale en la lista ni en el resumen', function () {
    $admin = Personas::con(4);
    $cambio = fn (string $cuando) => DB::table('audit.audits')->insert([
        'user_type' => User::class, 'user_id' => $admin->getKey(), 'event' => 'updated',
        'auditable_type' => User::class, 'auditable_id' => $admin->getKey(), 'created_at' => $cuando,
        'old_values' => json_encode(['name' => 'Antes']), 'new_values' => json_encode(['name' => 'Después']),
    ]);
    $cambio(now()->toDateTimeString());
    $cambio(FechasDelPanel::FUERA);
    Sanctum::actingAs($admin);

    $hoy = $this->getJson("/v1/admin/audits?page=1&search={$admin->email}&".FechasDelPanel::hoy())->assertOk();
    $aquel = $this->getJson("/v1/admin/audits?page=1&search={$admin->email}&desde=2020-01-15&hasta=2020-01-15")
        ->assertOk();

    expect(collect($hoy->json('data'))->pluck('created_at')->filter(fn ($f) => str_starts_with($f, '2020')))->toBeEmpty()
        ->and($hoy->json('summary.total'))->toBe($hoy->json('meta.total'))
        ->and($aquel->json('meta.total'))->toBe(1)->and($aquel->json('summary.actualizados'))->toBe(1);
});
