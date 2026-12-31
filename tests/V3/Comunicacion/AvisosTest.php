<?php

declare(strict_types=1);

use App\Services\Avisos;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

it('la campana lista los avisos propios con los nombres de antes y los marca leídos', function () {
    $vecino = Personas::con(1);
    $primero = Avisos::para($vecino->getKey(), 'pedido_aceptado', 'Tu pedido va', ['chat_id' => 7], push: false);
    Avisos::para($vecino->getKey(), 'pedido_listo', 'Ya salió', push: false);
    $ajeno = Avisos::para(Personas::con(1)->getKey(), 'pedido_listo', 'De otro', push: false);

    Sanctum::actingAs($vecino);
    $lista = $this->getJson('/v1/users/notifications')->assertOk()->assertJsonPath('unread', 2)->json('notifications');
    expect($lista)->toHaveCount(2)
        ->and(array_keys($lista[0]))->toEqualCanonicalizing(['notification_id', 'user_id', 'tipo', 'message', 'datos', 'read', 'date', 'state', 'atendido', 'atendido_texto'])
        ->and($lista[1]['tipo'])->toBe('pedido_aceptado')->and($lista[1]['datos'])->toBe(['chat_id' => 7])
        ->and($lista[1]['read'])->toBeFalse()->and($lista[1]['state'])->toBe(1);

    $this->putJson('/v1/users/notifications/read', ['notification_id' => $primero->notification_id])->assertOk();
    $this->putJson('/v1/users/notifications/read', ['notification_id' => $ajeno->notification_id])->assertNotFound();
    $this->getJson('/v1/users/notifications')->assertJsonPath('unread', 1);

    $this->putJson('/v1/users/notifications/read-all')->assertOk()->assertJsonPath('count', 1);
    expect(DB::table('notifications')->where('id', $ajeno->notification_id)->value('is_read'))->toBeFalse();
});

it('ADR-008 §3: la poda borra solo los avisos leídos de más de 90 días', function () {
    $quien = Personas::con(1)->getKey();
    $aviso = fn (bool $leido, int $dias) => DB::table('notifications')->insertGetId([
        'user_id' => $quien, 'type' => 'x', 'message' => 'm', 'is_read' => $leido,
        'notified_at' => now()->subDays($dias), 'status' => 1,
    ]);
    $viejoLeido = $aviso(true, 91);
    $viejoSinLeer = $aviso(false, 200);
    $recienteLeido = $aviso(true, 89);
    DB::table('chats')->insert(['type' => 'private']);
    $chats = DB::table('chats')->count();

    $this->artisan('avisos:podar', ['--seco' => true])->assertSuccessful();
    expect(DB::table('notifications')->where('id', $viejoLeido)->exists())->toBeTrue();

    $this->artisan('avisos:podar')->assertSuccessful();
    expect(DB::table('notifications')->where('user_id', $quien)->orderBy('id')->pluck('id')->all())
        ->toBe([$viejoSinLeer, $recienteLeido])
        ->and(DB::table('chats')->count())->toBe($chats)
        ->and(DB::table('platform_settings')->where('key', 'operacion.ultima_poda_avisos')->exists())->toBeTrue();
});

it('la poda de avisos está programada todos los días', function () {
    $tarea = collect(app(Schedule::class)->events())->first(fn ($t) => str_contains((string) $t->command, 'avisos:podar'));

    expect($tarea)->not->toBeNull()->and($tarea->expression)->toBe('15 4 * * *');
});
