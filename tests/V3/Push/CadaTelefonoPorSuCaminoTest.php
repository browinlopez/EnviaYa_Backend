<?php

declare(strict_types=1);

use App\Models\DeviceToken;
use App\Models\User;
use App\Services\Push\PushApns;
use App\Services\Push\PushFirebase;
use App\Services\Push\PushSegunPlataforma;
use App\Services\Push\ResultadoPush;
use App\Services\Push\TransportePush;

// Un token de iPhone mandado a Firebase se pierde: cada teléfono va por su transporte.
function transporteEspia(): object
{
    return new class
    {
        public array $recibidos = [];

        public function enviar(array $tokens, string $t, string $c, array $d = []): array
        {
            $this->recibidos = array_merge($this->recibidos, $tokens);

            return array_fill_keys($tokens, ResultadoPush::entregado());
        }

        public function configurado(): bool
        {
            return true;
        }

        public function nombre(): string
        {
            return 'espía';
        }
    };
}

function telefono(string $token, string $plataforma): string
{
    $user = User::factory()->create();

    DeviceToken::create([
        'user_id' => $user->user_id,
        'token' => $token,
        'platform' => $plataforma,
    ]);

    return $token;
}

it('el token de un iPhone NO se manda a Firebase', function () {
    $ios = telefono(str_repeat('a', 64), 'ios');
    $android = telefono('token:de-firebase-android', 'android');

    $fcm = Mockery::mock(PushFirebase::class);
    $apns = Mockery::mock(PushApns::class);

    $apns->shouldReceive('configurado')->andReturn(true);

    $fcm->shouldReceive('enviar')
        ->once()
        ->with([$android], 'T', 'C', [])
        ->andReturn([$android => ResultadoPush::entregado()]);

    $apns->shouldReceive('enviar')
        ->once()
        ->with([$ios], 'T', 'C', [])
        ->andReturn([$ios => ResultadoPush::entregado()]);

    $router = new PushSegunPlataforma($fcm, $apns);
    $r = $router->enviar([$ios, $android], 'T', 'C');

    expect($r)->toHaveCount(2)
        ->and($r[$ios]->ok)->toBeTrue()
        ->and($r[$android]->ok)->toBeTrue();
});

it('un token que no está registrado va por Firebase', function () {
    $fcm = Mockery::mock(PushFirebase::class);
    $apns = Mockery::mock(PushApns::class);

    $apns->shouldReceive('configurado')->andReturn(true);

    $fcm->shouldReceive('enviar')
        ->once()
        ->with(['suelto'], 'T', 'C', [])
        ->andReturn(['suelto' => ResultadoPush::entregado()]);

    $apns->shouldNotReceive('enviar');

    (new PushSegunPlataforma($fcm, $apns))->enviar(['suelto'], 'T', 'C');
});

it('sin APNs configurado los iPhone fallan pero los Android siguen llegando', function () {
    $ios = telefono(str_repeat('b', 64), 'ios');
    $android = telefono('token:android-2', 'android');

    $fcm = Mockery::mock(PushFirebase::class);
    $apns = Mockery::mock(PushApns::class);

    $apns->shouldReceive('configurado')->andReturn(false);
    $apns->shouldNotReceive('enviar');

    $fcm->shouldReceive('enviar')
        ->once()
        ->with([$android], 'T', 'C', [])
        ->andReturn([$android => ResultadoPush::entregado()]);

    $r = (new PushSegunPlataforma($fcm, $apns))->enviar([$ios, $android], 'T', 'C');

    expect($r[$android]->ok)->toBeTrue()
        ->and($r[$ios]->ok)->toBeFalse()
        ->and($r[$ios]->permanente)->toBeFalse();
});

it('sin ningún teléfono no se llama a nadie', function () {
    $fcm = Mockery::mock(PushFirebase::class);
    $apns = Mockery::mock(PushApns::class);

    $fcm->shouldNotReceive('enviar');
    $apns->shouldNotReceive('enviar');

    expect((new PushSegunPlataforma($fcm, $apns))->enviar([], 'T', 'C'))->toBe([]);
});

it('el enrutador está enchufado de verdad cuando Firebase está configurado', function () {
    config([
        'services.fcm.project_id' => 'proyecto-de-prueba',
        'services.fcm.credentials_json' => base64_encode(json_encode([
            'type' => 'service_account',
            'project_id' => 'proyecto-de-prueba',
            'client_email' => 'x@y.iam.gserviceaccount.com',
            'private_key' => '-----BEGIN PRIVATE KEY-----\nx\n-----END PRIVATE KEY-----\n',
        ])),
    ]);

    expect(app(TransportePush::class))->toBeInstanceOf(PushSegunPlataforma::class);
});
