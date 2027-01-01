<?php

declare(strict_types=1);

use App\Models\Marketing\PushCampaign;
use App\Models\User;
use App\Services\Push\EnvioDeCampana;
use App\Services\Push\ResultadoPush;
use App\Services\Push\TransportePush;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// Una campaña enviada se corrige o se retira de la app; al teléfono no se le vuelve a mandar nada.
beforeEach(function () {
    Queue::fake();
    // Firebase es un servicio real: aquí cualquier envío cuenta y la prueba lo delata.
    $this->envios = new ArrayObject;
    $envios = $this->envios;
    app()->instance(TransportePush::class, new class($envios) implements TransportePush
    {
        public function __construct(private ArrayObject $envios) {}

        public function nombre(): string
        {
            return 'espía';
        }

        public function configurado(): bool
        {
            return true;
        }

        public function enviar(array $tokens, string $titulo, string $cuerpo, array $datos = []): array
        {
            $this->envios->append($tokens);

            return array_fill_keys($tokens, ResultadoPush::entregado());
        }
    });
});

// Enviada a todos los compradores: deja sus avisos en la campana como en producción.
function campanaEnviada(array $datos = []): array
{
    $ana = Personas::con(1);
    $beto = Personas::con(1);
    $p = PushCampaign::create($datos + ['title' => 'Domicilio gratis', 'body' => 'Solo hoy', 'state' => 0, 'segment' => ['roles' => [1]]]);
    app(EnvioDeCampana::class)->enviar((int) $p->id);

    return [$p->fresh(), $ana, $beto];
}

function avisoDeLaCampana(User $u, PushCampaign $p): ?object
{
    return DB::table('notifications')->where('user_id', $u->getKey())->where('type', 'anuncio')
        ->where('data->campaign_id', (string) $p->id)->first();
}

it('corrige título y texto de una enviada en la campana de cada uno, sin reenviar ni cambiar su alcance', function () {
    [$p, $ana] = campanaEnviada();
    $otra = PushCampaign::create(['title' => 'Domicilio gratis', 'body' => 'Solo hoy', 'state' => 0, 'segment' => ['roles' => [1]]]);
    app(EnvioDeCampana::class)->enviar((int) $otra->id);
    $antes = $p->only(['segment', 'scheduled_at', 'sent_at', 'recipients_count', 'devices_count']);
    Queue::fake();

    Sanctum::actingAs($admin = Personas::con(4));
    $this->putJson("/v1/admin/marketing/push/{$p->id}", [
        'title' => 'Domicilio gratis', 'body' => 'Solo hoy hasta las 8 p. m.', 'segment' => ['roles' => [4]], 'scheduled_at' => now()->addDay(),
    ])->assertOk()->assertJsonPath('corrected', $p->recipients_count)->assertJsonPath('data.body', 'Solo hoy hasta las 8 p. m.');

    Queue::assertNothingPushed();
    expect($this->envios)->toHaveCount(0);
    $p->refresh();
    expect($p->only(array_keys($antes)))->toEqual($antes)
        ->and($p->edited_at)->not->toBeNull()->and((int) $p->edited_by)->toBe((int) $admin->getKey());
    expect(avisoDeLaCampana($ana, $p)->message)->toBe("Domicilio gratis\nSolo hoy hasta las 8 p. m.")
        ->and(avisoDeLaCampana($ana, $otra)->message)->toBe("Domicilio gratis\nSolo hoy");

    $rastro = DB::table('audit.audits_panel')->where('auditable_type', PushCampaign::class)->where('auditable_id', $p->id)
        ->where('event', 'editada_tras_enviar')->sole();
    expect(json_decode($rastro->old_values, true))->toEqual(['title' => 'Domicilio gratis', 'body' => 'Solo hoy'])
        ->and((int) $rastro->user_id)->toBe((int) $admin->getKey());

    $this->getJson('/v1/admin/marketing/push')->assertOk()->assertJsonPath('data.0.id', $otra->id)
        ->assertJsonPath('data.1.edited_at', $p->edited_at->format(DATE_ATOM));
});

it('una enviada no acepta título ni texto vacíos', function () {
    [$p] = campanaEnviada();
    Sanctum::actingAs(Personas::con(4));

    $this->putJson("/v1/admin/marketing/push/{$p->id}", ['title' => '', 'body' => 'x'])->assertUnprocessable();
    expect($p->fresh()->edited_at)->toBeNull();
});

it('retirar una enviada la saca de la campana de la app sin borrar nada', function () {
    [$p, $ana, $beto] = campanaEnviada();
    Sanctum::actingAs(Personas::con(4));

    $this->postJson("/v1/admin/marketing/push/{$p->id}/withdraw")->assertOk()->assertJsonPath('withdrawn', $p->recipients_count);
    $this->postJson("/v1/admin/marketing/push/{$p->id}/withdraw")->assertOk()->assertJsonPath('withdrawn', 0);

    expect($p->fresh()->withdrawn_at)->not->toBeNull()
        ->and(avisoDeLaCampana($beto, $p)->status)->toBe(0)
        ->and(DB::table('audit.audits_panel')->where('auditable_id', $p->id)->where('event', 'retirada_de_la_app')->count())->toBe(1);
    $this->putJson("/v1/admin/marketing/push/{$p->id}", ['title' => 'a', 'body' => 'b'])->assertUnprocessable();

    Sanctum::actingAs($ana);
    $avisos = collect($this->getJson('/v1/users/notifications')->assertOk()->json('notifications'));
    expect($avisos->where('message', "Domicilio gratis\nSolo hoy"))->toHaveCount(0);
});

it('una sin enviar no se retira: se cancela', function () {
    $p = PushCampaign::create(['title' => 'Borrador', 'body' => 'x', 'state' => 0]);
    Sanctum::actingAs(Personas::con(4));

    $this->postJson("/v1/admin/marketing/push/{$p->id}/withdraw")->assertUnprocessable();
    $this->postJson('/v1/admin/marketing/push/999999/withdraw')->assertNotFound();
});
