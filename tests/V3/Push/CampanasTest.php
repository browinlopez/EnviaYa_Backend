<?php

declare(strict_types=1);

use App\Jobs\EnviarAvisoPush;
use App\Jobs\EnviarLotePush;
use App\Models\DeviceToken;
use App\Models\Marketing\PushCampaign;
use App\Models\User;
use App\Services\Push\EntregaDelPush;
use App\Services\Push\EnvioDeCampana;
use App\Services\Push\Notificador;
use App\Services\Push\ResultadoPush;
use App\Services\Push\TransportePush;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

beforeEach(fn () => Queue::fake());

afterEach(fn () => Carbon::setTestNow());

// Un proveedor de mentira: responde lo que diga `$respuestas` y anota cada envío.
function proveedorDePush(array $respuestas = [], bool $listo = true): object
{
    $espia = new class($respuestas, $listo) implements TransportePush
    {
        public array $envios = [];

        public function __construct(public array $respuestas, private bool $listo) {}

        public function nombre(): string
        {
            return 'espía';
        }

        public function configurado(): bool
        {
            return $this->listo;
        }

        public function enviar(array $tokens, string $titulo, string $cuerpo, array $datos = []): array
        {
            $salida = [];
            foreach ($tokens as $t) {
                $this->envios[] = ['token' => $t, 'titulo' => $titulo, 'datos' => $datos];
                $salida[$t] = $this->respuestas[$t] ?? ResultadoPush::entregado();
            }

            return $salida;
        }
    };
    app()->instance(TransportePush::class, $espia);

    return $espia;
}

function vecinoConTelefono(string $token, int $rol = 1): User
{
    $u = Personas::con($rol);
    DeviceToken::create(['user_id' => $u->getKey(), 'token' => $token, 'platform' => 'android']);

    return $u;
}

function campana(array $datos = []): PushCampaign
{
    return PushCampaign::create($datos + ['title' => 'Ya abrimos', 'body' => 'Haz tu primer pedido', 'state' => 0])->fresh();
}

function avisosDeCampana(User $u)
{
    return DB::table('notifications')->where('user_id', $u->getKey())->where('type', 'anuncio')->get();
}

it('sin filtros llega a todos los activos, queda en su campana y encola sus teléfonos', function () {
    proveedorDePush();
    $con = vecinoConTelefono('tok-camp-1');
    $sin = Personas::con(1);
    $apagado = vecinoConTelefono('tok-camp-apagado');
    DB::table('users')->where('id', $apagado->getKey())->update(['status' => 0]);
    $p = campana();

    Sanctum::actingAs(Personas::con(4));
    $activos = DB::table('users')->where('status', 1)->whereNull('deleted_at')->count();
    $this->postJson("/v1/admin/marketing/push/{$p->id}/send")->assertOk()->assertJsonPath('recipients', $activos);

    expect(avisosDeCampana($con))->toHaveCount(1)
        ->and(avisosDeCampana($con)->first()->message)->toBe("Ya abrimos\nHaz tu primer pedido")
        ->and(avisosDeCampana($sin))->toHaveCount(1)
        ->and(avisosDeCampana($apagado))->toHaveCount(0);
    Queue::assertPushedOn('campanas', EnviarLotePush::class, fn ($j) => in_array('tok-camp-1', $j->tokens, true)
        && ! in_array('tok-camp-apagado', $j->tokens, true));
});

it('enviarla dos veces no repite avisos ni lotes', function () {
    proveedorDePush();
    $u = vecinoConTelefono('tok-doble');
    $p = campana();
    $envio = app(EnvioDeCampana::class);

    expect($envio->enviar($p->id))->not->toBeNull()->and($envio->enviar($p->id))->toBeNull()
        ->and(avisosDeCampana($u))->toHaveCount(1);

    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/marketing/push/{$p->id}/send")->assertUnprocessable();
    $this->postJson("/v1/admin/marketing/push/{$p->id}/cancel")->assertUnprocessable();
});

it('el segmento por rol deja fuera a los demás', function () {
    proveedorDePush();
    $vecino = vecinoConTelefono('tok-seg-1');
    $tendero = vecinoConTelefono('tok-seg-2', 2);

    app(EnvioDeCampana::class)->enviar(campana(['segment' => ['roles' => [2]]])->id);

    expect(avisosDeCampana($vecino))->toHaveCount(0)->and(avisosDeCampana($tendero))->toHaveCount(1);
});

it('la programada sale a su hora, ni antes ni dos veces', function () {
    proveedorDePush();
    $u = vecinoConTelefono('tok-prog');
    Carbon::setTestNow('2026-12-24 09:00:00');
    $p = campana(['state' => 1, 'scheduled_at' => '2026-12-24T10:00']);

    $this->artisan('push:enviar-programadas')->assertSuccessful();
    expect($p->fresh()->sent_at)->toBeNull();

    Carbon::setTestNow('2026-12-24 10:00:30');
    $this->artisan('push:enviar-programadas')->assertSuccessful();
    $this->artisan('push:enviar-programadas')->assertSuccessful();
    expect($p->fresh()->state)->toBe(PushCampaign::ENVIADA)->and(avisosDeCampana($u))->toHaveCount(1);
});

it('una programada vieja, un borrador o una cancelada no salen solas', function () {
    proveedorDePush();
    $ids = [
        campana(['state' => 1, 'scheduled_at' => now()->subDays(3)])->id,
        campana(['state' => 0, 'scheduled_at' => now()->subMinute()])->id,
        campana(['state' => 3, 'scheduled_at' => now()->subMinute()])->id,
    ];

    $this->artisan('push:enviar-programadas')->assertSuccessful();

    expect(PushCampaign::whereKey($ids)->whereNotNull('sent_at')->count())->toBe(0);
    Queue::assertNotPushed(EnviarLotePush::class);
});

it('sin proveedor la programada no se quema', function () {
    proveedorDePush(listo: false);
    $p = campana(['state' => 1, 'scheduled_at' => now()->subMinute()]);

    $this->artisan('push:enviar-programadas')->assertSuccessful();

    expect($p->fresh()->sent_at)->toBeNull();
});

it('la hora programada vuelve al panel en hora de Colombia', function () {
    $p = campana(['state' => 1, 'scheduled_at' => '2026-12-24T15:00']);

    expect(substr((string) $p->toArray()['scheduled_at'], 0, 16))->toBe('2026-12-24T15:00');
});

it('un fallo pasajero se reintenta solo en ese teléfono y no cuenta como fallido', function () {
    foreach (['tok-r-1', 'tok-r-2', 'tok-r-3'] as $t) {
        vecinoConTelefono($t);
    }
    $espia = proveedorDePush([
        'tok-r-2' => ResultadoPush::falloTemporal('HTTP 503', reintentable: true),
        'tok-r-3' => ResultadoPush::tokenMuerto('UNREGISTERED'),
    ]);
    $p = campana();
    (new EnviarLotePush($p->id, ['tok-r-1', 'tok-r-2', 'tok-r-3']))->handle(app(Notificador::class));

    expect((int) $p->fresh()->delivered_count)->toBe(1)->and((int) $p->fresh()->failed_count)->toBe(1)
        ->and(DeviceToken::vivos()->where('token', 'tok-r-3')->exists())->toBeFalse()
        ->and(DeviceToken::vivos()->where('token', 'tok-r-2')->exists())->toBeTrue();
    $otro = Queue::pushed(EnviarLotePush::class)->sole();
    expect($otro->tokens)->toBe(['tok-r-2'])->and($otro->intento)->toBe(2)->and($otro->delay)->toBe(30);

    $espia->respuestas = [];
    $otro->handle(app(Notificador::class));
    expect((int) $p->fresh()->delivered_count)->toBe(2)
        ->and(collect($espia->envios)->countBy('token')->all())->toBe(['tok-r-1' => 1, 'tok-r-2' => 2, 'tok-r-3' => 1]);
});

it('al tercer intento se rinde y lo cuenta como fallido', function () {
    vecinoConTelefono('tok-fin');
    proveedorDePush(['tok-fin' => ResultadoPush::falloTemporal('HTTP 503', reintentable: true)]);
    $p = campana();
    $lote = new EnviarLotePush($p->id, ['tok-fin']);
    $lote->intento = 3;
    $lote->handle(app(Notificador::class));

    expect((int) $p->fresh()->failed_count)->toBe(1);
    Queue::assertNotPushed(EnviarLotePush::class);
});

it('repetir un lote que se cortó no le suena dos veces a nadie', function () {
    vecinoConTelefono('tok-corte');
    $espia = proveedorDePush();
    $p = campana();
    $lote = new EnviarLotePush($p->id, ['tok-corte']);
    $lote->handle(app(Notificador::class));
    $lote->handle(app(Notificador::class));

    expect($espia->envios)->toHaveCount(1)->and((int) $p->fresh()->delivered_count)->toBe(1)
        ->and($espia->envios[0]['datos'])->toMatchArray([
            'tipo' => 'anuncio', 'rol' => '1', EntregaDelPush::ETIQUETA => 'campana-'.$p->id,
        ]);
});

it('un lote encolado antes de este cambio todavía se puede leer', function () {
    // Laravel no guarda los valores por defecto: así llega un lote de la versión anterior.
    $viejo = serialize(new EnviarLotePush(1, ['a']));

    expect($viejo)->not->toContain('intento')->and(unserialize($viejo)->intento)->toBe(1);
});

it('el aviso de un pedido se reintenta solo en el teléfono que falló', function () {
    $u = vecinoConTelefono('tok-a-1');
    DeviceToken::create(['user_id' => $u->getKey(), 'token' => 'tok-a-2', 'platform' => 'android']);
    $espia = proveedorDePush(['tok-a-2' => ResultadoPush::falloTemporal('HTTP 503', reintentable: true)]);
    (new EnviarAvisoPush($u->getKey(), 'T', 'C'))->handle($espia);

    $otro = Queue::pushed(EnviarAvisoPush::class)->sole();
    $espia->envios = [];
    $otro->intento = 3;
    $otro->handle($espia);

    expect(array_column($espia->envios, 'token'))->toBe(['tok-a-2'])
        ->and(Queue::pushed(EnviarAvisoPush::class))->toHaveCount(1);
});
