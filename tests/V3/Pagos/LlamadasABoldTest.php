<?php

declare(strict_types=1);

use App\Services\BoldService;
use Illuminate\Support\Facades\Http;

// Llamar cada método basta: una recursión en peticion() tumbaba todos los pagos con un fatal.
function clienteBoldDePrueba(): BoldService
{
    config([
        'services.bold.base_url' => 'https://api.bold.test',
        'services.bold.api_key' => 'clave-de-prueba',
    ]);

    return app(BoldService::class);
}

it('las siete llamadas completan y van a donde tienen que ir', function () {
    Http::fake(['*' => Http::response(['ok' => true], 200)]);

    $bold = clienteBoldDePrueba();

    $bold->createIntent(['amount' => 1000]);
    $bold->makePayment(['token' => 'tok']);
    $bold->anular('TX-1');
    $bold->devolver('REF-1', 'TX-1', 'el cliente cancelo');
    $bold->estadoDeDevolucion('TX-1');
    $bold->bancosPse();
    $bold->checkPayment('REF-1');

    $pedidas = [];

    Http::assertSentCount(7);

    Http::assertSent(function ($request) use (&$pedidas) {
        $pedidas[] = $request->method().' '.$request->url();

        return true;
    });

    expect($pedidas)->toBe([
        'POST https://api.bold.test/v1/payment-intent',
        'POST https://api.bold.test/v1/payment',
        'POST https://api.bold.test/v1/payment/void',
        'POST https://api.bold.test/v1/payment/refund',
        'GET https://api.bold.test/v1/payment/refund/TX-1',
        'GET https://api.bold.test/v1/payment/pse/banks',
        'GET https://api.bold.test/v1/payment/REF-1',
    ]);
});

it('todas se identifican con la clave de la pasarela', function () {
    Http::fake(['*' => Http::response([], 200)]);

    clienteBoldDePrueba()->bancosPse();

    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'x-api-key clave-de-prueba')
        && $request->hasHeader('Accept', 'application/json'));
});

it('un fallo de la pasarela se propaga con el cuerpo que contesto', function () {
    Http::fake(['*' => Http::response('{"errors":["tarjeta vencida"]}', 422)]);

    expect(fn () => clienteBoldDePrueba()->makePayment(['token' => 'tok']))
        ->toThrow(Exception::class, '{"errors":["tarjeta vencida"]}');
});
