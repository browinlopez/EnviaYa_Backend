<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\Marketing\DailyPushMessage;
use App\Models\Marketing\DailyPushSlot;
use App\Models\Marketing\PushCampaign;
use App\Services\Push\MensajesDeTodosLosDias;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// Mañana, almuerzo y tarde: salen solos a su hora, a compradores, turnando los textos.

function aLas(string $cuando): array
{
    Carbon::setTestNow($cuando);

    return app(MensajesDeTodosLosDias::class)->programarLosQueTocan(CarbonImmutable::parse($cuando));
}

it('a las 7:30 deja programado el de la mañana para compradores, y no lo repite ese día', function () {
    $manana = DailyPushSlot::where('code', 'manana')->firstOrFail();
    $primero = $manana->messages()->first();

    expect(aLas('2027-01-10 07:29:00'))->toBe([]);
    $ids = aLas('2027-01-10 07:30:00');
    expect($ids)->toHaveCount(1);

    $p = PushCampaign::findOrFail($ids[0]);
    expect($p->title)->toBe($primero->title)
        ->and($p->segment)->toBe(['roles' => [1]])
        ->and($p->state)->toBe(PushCampaign::PROGRAMADA)
        ->and($p->scheduled_at->format('H:i'))->toBe('07:30')
        ->and(PushCampaign::query()->porEnviar()->pluck('id')->all())->toContain($p->id);

    expect(aLas('2027-01-10 07:31:00'))->toBe([]);
});

it('cada día sale el texto siguiente y al final vuelve al primero, saltando los apagados', function () {
    $tarde = DailyPushSlot::where('code', 'tarde')->firstOrFail();
    [$a, $b, $c] = $tarde->messages()->get()->all();
    $b->update(['is_active' => false]);

    $titulo = fn (array $ids) => PushCampaign::findOrFail($ids[0])->title;
    expect($titulo(aLas('2027-01-10 17:30:00')))->toBe($a->title)
        ->and($titulo(aLas('2027-01-11 17:30:00')))->toBe($c->title)
        ->and($titulo(aLas('2027-01-12 17:30:00')))->toBe($a->title);
});

it('pasado el margen ya no sale, y un horario apagado o con otra hora se respeta', function () {
    DailyPushSlot::where('code', 'almuerzo')->update(['is_active' => false]);
    DailyPushSlot::where('code', 'tarde')->update(['send_time' => '18:15']);

    expect(aLas('2027-01-10 07:55:00'))->toBe([])
        ->and(aLas('2027-01-10 11:30:00'))->toBe([])
        ->and(aLas('2027-01-10 17:30:00'))->toBe([])
        ->and(aLas('2027-01-10 18:15:00'))->toHaveCount(1);
});

it('marketing edita la hora y los textos; quien solo consulta los ve y no los cambia', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'marketing', 'nivel' => Area::NIVEL_CONSULTA]));
    $lista = $this->getJson('/v1/admin/marketing/push/diarios')->assertOk()->json('data');
    expect(array_column($lista, 'code'))->toBe(['manana', 'almuerzo', 'tarde'])
        ->and($lista[0]['send_time'])->toBe('07:30')
        ->and($lista[0]['messages'])->toHaveCount(3)
        ->and($lista[0]['next_message_id'])->toBe($lista[0]['messages'][0]['id']);
    $this->putJson("/v1/admin/marketing/push/diarios/{$lista[0]['id']}", ['send_time' => '08:00'])->assertForbidden();

    Sanctum::actingAs(Personas::con(4, ['area' => 'marketing']));
    $slot = $lista[0]['id'];
    $this->putJson("/v1/admin/marketing/push/diarios/{$slot}", ['send_time' => '25:00'])->assertUnprocessable();
    $this->putJson("/v1/admin/marketing/push/diarios/{$slot}", ['send_time' => '08:00', 'is_active' => false])->assertOk();
    expect(DailyPushSlot::find($slot)->is_active)->toBeFalse();

    $nuevo = $this->postJson("/v1/admin/marketing/push/diarios/{$slot}/mensajes", ['title' => 'Hola', 'body' => 'Pide ya'])
        ->assertCreated()->json('id');
    $this->putJson("/v1/admin/marketing/push/diarios/mensajes/{$nuevo}", ['body' => 'Pide ahora'])->assertOk();
    expect(DailyPushMessage::find($nuevo)->body)->toBe('Pide ahora');
    $this->deleteJson("/v1/admin/marketing/push/diarios/mensajes/{$nuevo}")->assertOk();
    $this->postJson("/v1/admin/marketing/push/diarios/{$slot}/mensajes", ['title' => 'Sin texto'])->assertUnprocessable();
});
