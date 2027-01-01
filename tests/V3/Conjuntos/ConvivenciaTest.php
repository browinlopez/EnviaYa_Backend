<?php

declare(strict_types=1);

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexIncident;
use App\Services\Conjuntos\ConvivenciaDelConjunto;
use App\Services\Conjuntos\ModulosDelConjunto;
use App\Services\Identidad\BajaDeLaCuenta;
use App\Services\Identidad\CopiaDeLosDatos;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;

// La administración cuenta el hecho y el apartamento responde; el sistema no sanciona.
beforeEach(function () {
    Queue::fake();
    config(['filesystems.disks.r2.key' => 'prueba']);
    Storage::fake('r2');
    Storage::disk('r2')->buildTemporaryUrlsUsing(fn ($ruta) => "https://fotos.test/{$ruta}");
});

function conConvivencia(): Conjunto
{
    $c = Conjunto::armar();
    app(ModulosDelConjunto::class)->cambiar($c->id, 'convivencia', true, (int) $c->dueno->getKey());

    return $c;
}

function llamadoA(Conjunto $c, string $apto = '101', array $mas = []): int
{
    Sanctum::actingAs($c->dueno);

    return test()->post('/v1/conjunto/convivencia', $mas + [
        'tower' => '1', 'apartment' => $apto, 'category' => 'ruido', 'subject' => 'Música a la madrugada', 'description' => 'El sábado a la 1 a. m.',
        'happened_at' => now()->subHour()->toIso8601String(),
    ], ['Accept' => 'application/json'])->assertCreated()->json('id');
}

it('llega al apartamento con sus fotos, responde cualquiera de la casa y la administración lo cierra', function () {
    $c = conConvivencia();
    $ana = $c->vecino('1', '101');
    $beto = $c->vecino('1', '101');
    $this->travel(1)->minutes();
    $id = llamadoA($c, mas: ['photos' => [UploadedFile::fake()->createWithContent('f.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='))]]);
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'convivencia' && count($j->vecinos) === 2 && ! str_contains($j->mensaje, 'Música'));

    Sanctum::actingAs($ana);
    $this->getJson('/v1/mi-conjunto/convivencia')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'enviado');
    $this->getJson("/v1/mi-conjunto/convivencia/{$id}")->assertOk()->assertJsonCount(1, 'data.photos');
    Sanctum::actingAs($beto);
    $this->postJson("/v1/mi-conjunto/convivencia/{$id}/mensajes", ['body' => 'No fuimos nosotros.'])->assertCreated()->assertJsonPath('status', 'respondido');
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'convivencia_respondida');

    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/convivencia')->assertJsonPath('cifras.respondido', 1)->assertJsonPath('data.0.apartment', '101');
    $r = $this->getJson("/v1/conjunto/convivencia/{$id}")->assertJsonPath('data.messages.0.body', 'No fuimos nosotros.');
    expect($r->getContent())->not->toContain($beto->name)->not->toContain($beto->email);
    $this->postJson("/v1/conjunto/convivencia/{$id}/mensajes", ['body' => 'Gracias, lo revisamos.'])->assertOk();
    $this->postJson("/v1/conjunto/convivencia/{$id}/cerrar", [])->assertStatus(422);
    $this->postJson("/v1/conjunto/convivencia/{$id}/cerrar", ['body' => 'Aclarado.'])->assertOk()->assertJsonPath('status', 'cerrado');
    Sanctum::actingAs($ana);
    $this->getJson("/v1/mi-conjunto/convivencia/{$id}")->assertJsonPath('data.resolution', 'Aclarado.');
    $this->postJson("/v1/mi-conjunto/convivencia/{$id}/mensajes", ['body' => 'Otra cosa'])->assertStatus(409);
});

it('guarda la hora en que pasó, aunque el navegador la mande en UTC', function () {
    $id = llamadoA(conConvivencia(), mas: ['happened_at' => '2026-12-20T05:01:00.000Z']);
    expect($this->getJson("/v1/conjunto/convivencia/{$id}")->json('data.happened_at'))->toBe('2026-12-20T00:01:00-05:00');
});

it('sin respuesta no se cierra antes de cinco días', function () {
    $c = conConvivencia();
    $id = llamadoA($c);
    $this->postJson("/v1/conjunto/convivencia/{$id}/cerrar", ['body' => 'Listo'])->assertStatus(409);
    $this->travel(4)->days();
    $this->postJson("/v1/conjunto/convivencia/{$id}/cerrar", ['body' => 'Listo'])->assertStatus(409);
    $this->travel(25)->hours();
    $this->postJson("/v1/conjunto/convivencia/{$id}/cerrar", ['body' => 'Listo'])->assertOk();
});

it('el anulado desaparece de la app, y ni el vecino de al lado ni quien llega después ven nada', function () {
    $c = conConvivencia();
    $ana = $c->vecino('1', '101');
    $otra = $c->vecino('1', '102');
    $this->travel(1)->minutes();
    $id = llamadoA($c);
    $anulado = llamadoA($c);
    $this->postJson("/v1/conjunto/convivencia/{$anulado}/anular", ['body' => 'Era otro apartamento'])->assertOk();
    Sanctum::actingAs($ana);
    $this->getJson('/v1/mi-conjunto/convivencia')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
    $this->getJson("/v1/mi-conjunto/convivencia/{$anulado}")->assertNotFound();
    $this->travel(1)->minutes();
    foreach ([$otra, $c->vecino('1', '101')] as $ajeno) {
        Sanctum::actingAs($ajeno);
        $this->getJson('/v1/mi-conjunto/convivencia')->assertJsonCount(0, 'data');
        $this->getJson("/v1/mi-conjunto/convivencia/{$id}")->assertNotFound();
        $this->postJson("/v1/mi-conjunto/convivencia/{$id}/mensajes", ['body' => 'x'])->assertNotFound();
    }
});

it('el celador recibe rechazo en todo y otro conjunto no lo encuentra', function () {
    $c = conConvivencia();
    $id = llamadoA($c);
    Sanctum::actingAs($c->celador);
    $this->getJson('/v1/conjunto/convivencia')->assertForbidden();
    $this->postJson('/v1/conjunto/convivencia', [])->assertForbidden();
    $this->getJson('/v1/conjunto/me')->assertJsonMissingPath('permissions.convivencia')->assertJsonMissingPath('permissions.cartera');
    foreach ([[$c->celador, 403], [conConvivencia()->dueno, 404]] as [$quien, $codigo]) {
        Sanctum::actingAs($quien);
        $this->getJson("/v1/conjunto/convivencia/{$id}")->assertStatus($codigo);
        foreach (['mensajes', 'cerrar', 'anular'] as $a) {
            $this->postJson("/v1/conjunto/convivencia/{$id}/{$a}", ['body' => 'x'])->assertStatus($codigo);
        }
    }
    Sanctum::actingAs($c->dueno);
    $this->postJson('/v1/conjunto/convivencia', ['tower' => '99', 'apartment' => '101', 'category' => 'ruido', 'subject' => 'x', 'description' => 'x', 'happened_at' => now()->subHour()->toIso8601String()])->assertStatus(422);
});

it('nacen apagados y Administración los prende: el abogado ya los revisó', function () {
    $c = Conjunto::armar();
    Sanctum::actingAs(Personas::con(4));
    $ruta = "/v1/admin/complexes/{$c->id}/modulos";
    $lista = collect($this->getJson($ruta)->assertOk()->json('data'));
    expect($lista->where('locked', true)->all())->toBe([]);
    foreach (['convivencia', 'cartera', 'recaudo', 'censo', 'asamblea'] as $m) {
        expect(app(ModulosDelConjunto::class)->prendido($c->id, $m))->toBeFalse();
        $this->putJson($ruta, ['module' => $m, 'enabled' => true])->assertOk();
        expect(app(ModulosDelConjunto::class)->prendido($c->id, $m))->toBeTrue();
    }
});

it('a los dos años de cerrado se borra; la copia de datos lo trae y al cerrar la cuenta se quita lo escrito', function () {
    $c = conConvivencia();
    $ana = $c->vecino('1', '101');
    $this->travel(1)->minutes();
    $id = llamadoA($c);
    Sanctum::actingAs($ana);
    $this->postJson("/v1/mi-conjunto/convivencia/{$id}/mensajes", ['body' => 'Secreto de Ana'])->assertCreated();
    $titulos = array_column(app(CopiaDeLosDatos::class)->de((int) $ana->getKey())['secciones'], 'titulo');
    expect($titulos)->toContain('Llamados de convivencia a tu apartamento');
    app(BajaDeLaCuenta::class)->repasar((int) $ana->getKey());
    expect(DB::table('complex_incident_messages')->where('incident_id', $id)->value('body'))->not->toContain('Ana');

    Sanctum::actingAs($c->dueno);
    $this->postJson("/v1/conjunto/convivencia/{$id}/cerrar", ['body' => 'Listo'])->assertOk();
    $this->travel(23)->months();
    app(ConvivenciaDelConjunto::class)->podar();
    expect(ComplexIncident::whereKey($id)->exists())->toBeTrue();
    $this->travel(2)->months();
    app(ConvivenciaDelConjunto::class)->podar();
    expect(ComplexIncident::whereKey($id)->exists())->toBeFalse();
});
