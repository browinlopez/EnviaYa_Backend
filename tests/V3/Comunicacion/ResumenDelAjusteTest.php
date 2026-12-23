<?php

declare(strict_types=1);

use App\Models\Chat\Message;
use App\Services\PreordenDelChat;
use App\Support\Texto;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Ventas\Pedidos;

// Si el negocio ajusta, valida el cliente: le llega por escrito qué cambió, como un mensaje más.

/** @return array{0: Pedidos, 1: int, 2: array<string, mixed>, 3: array<string, object>} */
function pedidoParaResumir(): array
{
    $e = Pedidos::armar();
    $p = [
        'leche' => Surtido::oferta($e->negocio, 4200, 10),
        'pan' => Surtido::oferta($e->negocio, 3000, 10),
        'gaseosa' => Surtido::oferta($e->negocio, 5500, 10),
    ];
    DB::table('products')->where('id', $p['gaseosa']->product_id)->update(['name' => 'Gaseosa 1,5 L']);
    $tarjeta = ['type' => 'preorder', 'preorder_id' => 1733100000400, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [
            ['product_id' => $p['leche']->product_id, 'name' => 'Leche entera 1 L', 'image' => null, 'quantity' => 1, 'price' => 4200],
            ['product_id' => $e->arroz->product_id, 'name' => 'Arroz blanco 500 g', 'image' => null, 'quantity' => 2, 'price' => 3500],
            ['product_id' => $p['pan']->product_id, 'name' => 'Pan tajado 500 g', 'image' => null, 'quantity' => 1, 'price' => 3000],
        ]];
    Sanctum::actingAs($e->vecino);
    $mensaje = (int) test()->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');

    return [$e, $mensaje, $tarjeta, $p];
}

/** @param list<array<string, mixed>> $items */
function contestarParaResumir(Pedidos $e, int $mensaje, array $tarjeta, array $items): TestResponse
{
    Sanctum::actingAs($e->dueno);

    return test()->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje,
        'content' => [...$tarjeta, 'status' => 'confirmed', 'items' => $items]]);
}

/** @return list<Message> */
function resumenesDelChat(int $mensaje): array
{
    $chat = Message::whereKey($mensaje)->value('chat_id');

    return Message::where('chat_id', $chat)->where('id', '>', $mensaje)->orderBy('id')->get()->all();
}

it('reemplazo, cantidad bajada y producto quitado: un mensaje del negocio con lo tachado y los totales', function () {
    [$e, $mensaje, $tarjeta, $p] = pedidoParaResumir();

    contestarParaResumir($e, $mensaje, $tarjeta, [
        ['product_id' => $p['gaseosa']->product_id, 'reemplaza' => $p['leche']->product_id],
        [...$tarjeta['items'][1], 'quantity' => 1],
    ])->assertOk();

    $resumenes = resumenesDelChat($mensaje);
    expect($resumenes)->toHaveCount(1)
        ->and((int) $resumenes[0]->user_id)->toBe((int) $e->dueno->getKey())
        ->and($resumenes[0]->content)->toBe(implode("\n", [
            'Cambiamos tu pedido:',
            Texto::tachado('Leche entera 1 L ($4.200)').' → Gaseosa 1,5 L ($5.500)',
            'Arroz blanco 500 g: 2 → 1',
            Texto::tachado('Pan tajado 500 g').' — no lo tenemos',
            'Antes $14.200 · Ahora $9.000',
            'Si estás de acuerdo, toca «Ir a pagar». Si no, «Ya no lo quiero».',
            'Si prefieres otra cosa, escríbenos aquí y lo cambiamos.',
        ]));

    // Llega como cualquier mensaje del negocio; el «Ya puedes pagar» de antes ya no sale.
    $avisos = DB::table('notifications')->where('user_id', $e->vecino->getKey());
    expect((clone $avisos)->where('type', 'mensaje_nuevo')->count())->toBe(1)
        ->and((clone $avisos)->where('type', 'preorden_respondida')->count())->toBe(0);
});

it('con solo un reemplazo dice qué se cambió por qué', function () {
    [$e, $mensaje, $tarjeta, $p] = pedidoParaResumir();

    contestarParaResumir($e, $mensaje, $tarjeta, [
        ['product_id' => $p['gaseosa']->product_id, 'reemplaza' => $p['leche']->product_id],
        $tarjeta['items'][1], $tarjeta['items'][2],
    ])->assertOk();

    expect(resumenesDelChat($mensaje)[0]->content)
        ->toContain("\n".Texto::tachado('Leche entera 1 L ($4.200)').' → Gaseosa 1,5 L ($5.500)'."\n")
        ->toContain('Antes $14.200 · Ahora $15.500')
        ->not->toContain('no lo tenemos');
});

it('con solo una cantidad bajada', function () {
    [$e, $mensaje, $tarjeta] = pedidoParaResumir();

    contestarParaResumir($e, $mensaje, $tarjeta, [$tarjeta['items'][0], [...$tarjeta['items'][1], 'quantity' => 1], $tarjeta['items'][2]])
        ->assertOk();

    expect(explode("\n", resumenesDelChat($mensaje)[0]->content))
        ->toBe(['Cambiamos tu pedido:', 'Arroz blanco 500 g: 2 → 1', 'Antes $14.200 · Ahora $10.700',
            'Si estás de acuerdo, toca «Ir a pagar». Si no, «Ya no lo quiero».',
            'Si prefieres otra cosa, escríbenos aquí y lo cambiamos.']);
});

it('con solo un producto quitado', function () {
    [$e, $mensaje, $tarjeta] = pedidoParaResumir();

    contestarParaResumir($e, $mensaje, $tarjeta, [$tarjeta['items'][0], $tarjeta['items'][1]])->assertOk();

    expect(explode("\n", resumenesDelChat($mensaje)[0]->content))
        ->toContain(Texto::tachado('Pan tajado 500 g').' — no lo tenemos')
        ->toContain('Antes $14.200 · Ahora $11.200');
});

it('con el precio corregido', function () {
    [$e, $mensaje, $tarjeta] = pedidoParaResumir();

    contestarParaResumir($e, $mensaje, $tarjeta, [$tarjeta['items'][0], [...$tarjeta['items'][1], 'price' => 3000], $tarjeta['items'][2]])
        ->assertOk();

    expect(explode("\n", resumenesDelChat($mensaje)[0]->content))
        ->toContain('Arroz blanco 500 g: $3.500 → $3.000 c/u')
        ->toContain('Antes $14.200 · Ahora $13.200');
});

it('confirmada tal cual no manda resumen, y el «Ya puedes pagar» sigue', function () {
    [$e, $mensaje, $tarjeta] = pedidoParaResumir();

    contestarParaResumir($e, $mensaje, $tarjeta, $tarjeta['items'])->assertOk();

    expect(resumenesDelChat($mensaje))->toBe([])
        ->and(DB::table('notifications')->where('user_id', $e->vecino->getKey())->where('type', 'preorden_respondida')->count())->toBe(1);
});

it('un ajuste genera un solo mensaje aunque se reenvíe la misma tarjeta', function () {
    [$e, $mensaje, $tarjeta] = pedidoParaResumir();
    $ajustada = [$tarjeta['items'][0], $tarjeta['items'][1]];

    contestarParaResumir($e, $mensaje, $tarjeta, $ajustada)->assertOk();
    contestarParaResumir($e, $mensaje, $tarjeta, $ajustada)->assertStatus(409);
    // Aunque algo volviera a aplicarla, el historial dice que ya se avisó.
    $otra = app(PreordenDelChat::class)->aplicar(Message::findOrFail($mensaje),
        [...$tarjeta, 'status' => 'confirmed', 'items' => $ajustada, 'ajustada' => true], (int) $e->dueno->getKey());

    expect($otra)->toBeNull()
        ->and(resumenesDelChat($mensaje))->toHaveCount(1)
        ->and(DB::table('notifications')->where('user_id', $e->vecino->getKey())->where('type', 'mensaje_nuevo')->count())->toBe(1);
});
