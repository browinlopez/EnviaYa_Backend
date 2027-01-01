<?php

declare(strict_types=1);

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexCensus;
use App\Models\Conjunto\ComplexPayment;
use App\Models\Conjunto\ComplexPaymentSetting;
use App\Services\Conjuntos\AlertasDelConjunto;
use App\Services\Conjuntos\CensoDelConjunto;
use App\Services\Conjuntos\ModulosDelConjunto;
use App\Services\FotosDeCasos;
use App\Support\FotoLiviana;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;

// La plata llega a la cuenta del conjunto; el saldo es el corte menos lo pagado después.
beforeEach(function () {
    Queue::fake();
    config(['filesystems.disks.r2.key' => 'prueba']);
    Storage::fake('r2');
    Carbon::setTestNow('2027-02-10 10:00:00');
});
afterEach(fn () => Carbon::setTestNow());

function conRecaudo(): Conjunto
{
    $c = Conjunto::armar();
    foreach (['censo', 'cartera', 'recaudo'] as $m) {
        app(ModulosDelConjunto::class)->cambiar($c->id, $m, true, (int) $c->dueno->getKey());
    }

    return $c;
}

function quienPaga(Conjunto $c, string $torre, string $apto, string $tenencia = 'propietario')
{
    Sanctum::actingAs($quien = $c->vecino($torre, $apto));
    test()->putJson('/v1/mi-conjunto/censo', ['tenure' => $tenencia, 'vehicles' => [], 'pets' => []])->assertOk();
    app(CensoDelConjunto::class)->revisa($c->id, (int) ComplexCensus::where('complex_id', $c->id)->latest('id')->value('id'), (int) $c->dueno->getKey(), null);

    return $quien;
}

function debe(Conjunto $c, string $torre, string $apto, int $cuanto, string $corte = '2027-02-01', bool $nuevo = true): void
{
    Sanctum::actingAs($c->dueno);
    if ($nuevo) {
        test()->postJson('/v1/conjunto/cartera/cortes', ['corte' => $corte, 'copiar' => false])->assertCreated();
    }
    test()->postJson('/v1/conjunto/cartera/renglones', ['torre' => $torre, 'apartamento' => $apto, 'concepto' => 'Administración', 'periodo' => '2027-02', 'saldo' => $cuanto])->assertCreated();
}

function yaPague(int $valor, string $dia = '2027-02-05', array $mas = [])
{
    return test()->post('/v1/mi-conjunto/recaudo', $mas + [
        'amount' => $valor, 'paid_on' => $dia, 'method' => 'transferencia', 'proofs' => [UploadedFile::fake()->image('pago.jpg', 2400, 1800)],
    ], ['Accept' => 'application/json']);
}

function saldoDelApto($vecino): array
{
    Sanctum::actingAs($vecino);

    return test()->getJson('/v1/mi-conjunto/cartera')->assertOk()->json('data');
}

it('el vecino envía el pago, la administración lo confirma una sola vez y el saldo baja', function () {
    $c = conRecaudo();
    $ana = quienPaga($c, '1', '101');
    debe($c, '1', '101', 250000);
    Sanctum::actingAs($ana);
    $id = yaPague(200000)->assertCreated()->json('id');
    yaPague(200000)->assertStatus(409);
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'pago_por_confirmar' && ! str_contains($j->mensaje, '200'));
    // Mientras nadie lo confirme, el saldo sigue igual.
    expect(saldoDelApto($ana))->toMatchArray(['total' => 250000, 'pagado' => 0, 'saldo' => 250000]);

    Sanctum::actingAs($c->dueno);
    $this->getJson("/v1/conjunto/recaudo/{$id}")->assertOk()->assertJsonPath('data.baja_el_saldo', true)->assertJsonPath('data.parecido', null)
        ->assertJsonCount(1, 'data.comprobantes')->assertJsonPath('data.comprobantes.0.pdf', false);
    $this->postJson("/v1/conjunto/recaudo/{$id}/confirmar")->assertOk()->assertJsonPath('message', 'Pago confirmado. Recibo R-000001.');
    $this->postJson("/v1/conjunto/recaudo/{$id}/confirmar")->assertStatus(409);
    $this->getJson('/v1/conjunto/cartera')->assertJsonPath('data.0.saldo', 50000)->assertJsonPath('data.0.pagado', 200000)->assertJsonPath('totales.total', 50000);
    $this->getJson('/v1/conjunto/recaudo')->assertJsonPath('totales.recaudado_del_mes', 200000)->assertJsonPath('totales.por_confirmar', 0);
    expect(saldoDelApto($ana))->toMatchArray(['pagado' => 200000, 'saldo' => 50000]);

    // El recibo se abre con su enlace, y con la firma cambiada no.
    $enlace = $this->getJson('/v1/mi-conjunto/recaudo')->assertOk()->assertJsonPath('data.pagos.0.receipt', 'R-000001')->json('data.pagos.0.receipt_url');
    $ruta = parse_url($enlace, PHP_URL_PATH).'?'.parse_url($enlace, PHP_URL_QUERY);
    expect($this->get($ruta)->assertOk()->getContent())->toStartWith('%PDF');
    $this->get(str_replace("/{$id}/pdf", '/'.($id + 1).'/pdf', $ruta))->assertForbidden();

    // Anulado vuelve a deber, el recibo deja de abrir y su número no se repite.
    Sanctum::actingAs($c->dueno);
    $this->postJson("/v1/conjunto/recaudo/{$id}/anular", ['motivo' => 'Era de otro apartamento'])->assertOk();
    $this->get($ruta)->assertNotFound();
    $this->postJson('/v1/conjunto/recaudo', ['tower' => '1', 'apartment' => '101', 'amount' => 1000, 'paid_on' => '2027-02-10', 'method' => 'efectivo'])
        ->assertCreated()->assertJsonPath('message', 'Pago anotado. Recibo R-000002.');
    expect(saldoDelApto($ana)['saldo'])->toEqual(249000);
});

it('lo pagado antes del corte no se descuenta otra vez, ni al subir el corte siguiente', function () {
    $c = conRecaudo();
    $ana = quienPaga($c, '1', '101');
    debe($c, '1', '101', 100000, '2027-02-05');
    foreach (['2027-02-05' => false, '2027-02-06' => true] as $dia => $baja) {
        Sanctum::actingAs($ana);
        $id = yaPague(30000, $dia)->assertCreated()->json('id');
        Sanctum::actingAs($c->dueno);
        $this->getJson("/v1/conjunto/recaudo/{$id}")->assertJsonPath('data.baja_el_saldo', $baja);
        $this->postJson("/v1/conjunto/recaudo/{$id}/confirmar")->assertOk();
    }
    expect(saldoDelApto($ana)['saldo'])->toEqual(70000);
    debe($c, '1', '101', 80000, '2027-02-09');
    expect(saldoDelApto($ana))->toMatchArray(['pagado' => 0, 'saldo' => 80000]);
    // Con el módulo apagado, la cartera queda como la subieron.
    app(ModulosDelConjunto::class)->cambiar($c->id, 'recaudo', false, (int) $c->dueno->getKey());
    debe($c, '1', '101', 80000, '2027-02-01');
    expect(saldoDelApto($ana)['saldo'])->toEqual(80000);
});

it('rechazado dice por qué y deja enviarlo otra vez; un parecido se advierte', function () {
    $c = conRecaudo();
    $ana = quienPaga($c, '1', '101');
    $id = yaPague(50000)->json('id');
    Sanctum::actingAs($c->dueno);
    $this->postJson("/v1/conjunto/recaudo/{$id}/rechazar")->assertStatus(422);
    $this->postJson("/v1/conjunto/recaudo/{$id}/rechazar", ['motivo' => 'No se lee el valor'])->assertOk();
    Sanctum::actingAs($ana);
    $this->getJson('/v1/mi-conjunto/recaudo')->assertJsonPath('data.pagos.0.decision_note', 'No se lee el valor')->assertJsonPath('data.pagos.0.receipt_url', null);
    $dos = yaPague(50000)->assertCreated()->json('id');
    Sanctum::actingAs($c->dueno);
    $this->postJson("/v1/conjunto/recaudo/{$dos}/confirmar")->assertOk();
    Sanctum::actingAs($ana);
    $tres = yaPague(50000)->assertCreated()->json('id');
    Sanctum::actingAs($c->dueno);
    $this->getJson("/v1/conjunto/recaudo/{$tres}")->assertJsonPath('data.parecido', ['id' => $dos, 'status' => 'confirmado']);
});

it('cada quien ve lo suyo: ni otro apartamento, ni otro conjunto, ni el celador, ni quien se mudó', function () {
    $c = conRecaudo();
    $ana = quienPaga($c, '1', '101');
    $id = yaPague(50000)->json('id');
    // El arrendatario del mismo apartamento paga, pero no ve los pagos de los demás.
    $beto = quienPaga($c, '2', '201', 'arrendatario');
    $this->getJson('/v1/mi-conjunto/recaudo')->assertOk()->assertJsonCount(0, 'data.pagos');
    yaPague(70000)->assertCreated();
    $this->getJson('/v1/mi-conjunto/recaudo')->assertJsonCount(1, 'data.pagos');
    $caro = $c->vecino('2', '201');
    Sanctum::actingAs($caro);
    $this->getJson('/v1/mi-conjunto/recaudo')->assertJsonCount(0, 'data.pagos');

    $otro = conRecaudo();
    Sanctum::actingAs($otro->dueno);
    $this->getJson('/v1/conjunto/recaudo')->assertJsonCount(0, 'data');
    $this->getJson("/v1/conjunto/recaudo/{$id}")->assertNotFound();
    $this->postJson("/v1/conjunto/recaudo/{$id}/confirmar")->assertNotFound();
    Sanctum::actingAs($c->celador);
    foreach (['', "/{$id}", '/comprobantes'] as $r) {
        $this->getJson("/v1/conjunto/recaudo{$r}")->assertForbidden();
    }
    $this->postJson("/v1/conjunto/recaudo/{$id}/confirmar")->assertForbidden();
    expect(ComplexPayment::find($id)->status)->toBe('por_confirmar');

    $c->seMuda($ana, '3', '301');
    DB::table('complex_unit_memberships')->where('user_id', $ana->getKey())->whereNull('ended_at')->update(['confirmation_status' => 'confirmed']);
    Sanctum::actingAs($ana);
    $this->getJson('/v1/mi-conjunto/recaudo')->assertOk()->assertJsonCount(0, 'data.pagos');
});

it('cambiar la cuenta avisa a los administradores; las instrucciones no', function () {
    $c = conRecaudo();
    Sanctum::actingAs($c->dueno);
    $cuenta = ['bank' => 'Bancolombia', 'account_type' => 'ahorros', 'account_number' => '123-456789-00', 'due_day' => 10];
    $this->putJson('/v1/conjunto/recaudo/ajustes', ['account_number' => '1'])->assertStatus(422);
    $this->putJson('/v1/conjunto/recaudo/ajustes', ['pay_url' => 'http://banco.co'])->assertStatus(422);
    $this->putJson('/v1/conjunto/recaudo/ajustes', $cuenta)->assertOk();
    $this->putJson('/v1/conjunto/recaudo/ajustes', $cuenta + ['instructions' => 'Pon tu apartamento'])->assertOk();
    Queue::assertPushed(AvisarAlConjunto::class, 1);
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'cuenta_de_pago_cambiada' && $j->vecinos === [(int) $c->dueno->getKey()]);
    quienPaga($c, '1', '101');
    $this->getJson('/v1/mi-conjunto/recaudo')->assertJsonPath('data.como_pagar.account_number', '123-456789-00')->assertJsonPath('data.due_day', 10);
});

it('el comprobante se guarda liviano, se borra a los 90 días de decidido y el pago se queda', function () {
    $c = conRecaudo();
    quienPaga($c, '1', '101');
    $viejo = yaPague(50000)->json('id');
    $espera = yaPague(60000, '2027-02-04', ['proofs' => [UploadedFile::fake()->create('pago.pdf', 100, 'application/pdf')]])->assertCreated()->json('id');
    yaPague(1000, '2027-02-04', ['proofs' => [UploadedFile::fake()->create('x.pdf', 6000, 'application/pdf')]])->assertStatus(422);
    yaPague(1000, '2027-02-11')->assertStatus(422);
    $llave = DB::table('media_files')->where('entity_type', 'complex_payment')->where('entity_id', $viejo)->value('object_key');
    expect(getimagesizefromstring(Storage::disk('r2')->get($llave))[0])->toBe(1600);

    Sanctum::actingAs($c->dueno);
    $this->postJson("/v1/conjunto/recaudo/{$viejo}/confirmar")->assertOk();
    $zip = new ZipArchive;
    expect($zip->open($this->get('/v1/conjunto/recaudo/comprobantes?mes=2027-02')->assertOk()->baseResponse->getFile()->getPathname()))->toBeTrue()
        ->and($zip->numFiles)->toBe(2)->and($zip->getNameIndex(0))->toStartWith('torre-1-apto-101_2027-02-05_confirmado');
    $zip->close();

    Carbon::setTestNow('2027-05-10 10:00:00');
    app(FotosDeCasos::class)->podar();
    Storage::disk('r2')->assertExists($llave);
    Carbon::setTestNow('2027-05-12 10:00:00');
    app(FotosDeCasos::class)->podar();
    Storage::disk('r2')->assertMissing($llave);
    expect(DB::table('media_files')->where('entity_type', 'complex_payment')->pluck('entity_id')->all())->toBe([$espera])
        ->and(ComplexPayment::find($viejo)->recibo())->toBe('R-000001');
    $this->getJson("/v1/conjunto/recaudo/{$viejo}")->assertOk()->assertJsonCount(0, 'data.comprobantes')->assertJsonPath('data.files_until', '2027-05-11');
});

it('sin dónde guardar el comprobante no propone enviarlo sin él ni deja el pago a medias', function () {
    $c = conRecaudo();
    quienPaga($c, '1', '101');
    config(['filesystems.disks.r2.key' => null]);
    yaPague(50000)->assertStatus(409)->assertJsonPath('message', 'Ahora no podemos guardar archivos. Inténtalo más tarde.');
    expect(DB::table('complex_payments')->where('complex_id', $c->id)->count())->toBe(0);
});

it('endereza la foto que el celular guardó acostada', function () {
    $foto = imagecreatetruecolor(400, 200);
    imagefilledrectangle($foto, 0, 0, 400, 200, imagecolorallocate($foto, 200, 30, 30));
    for ($i = 0; $i < 4000; $i++) {
        imagesetpixel($foto, random_int(0, 399), random_int(0, 199), random_int(0, 0xFFFFFF));
    }
    ob_start();
    imagejpeg($foto, null, 100);
    $jpg = (string) ob_get_clean();
    $exif = "Exif\0\0II*\0".pack('V', 8).pack('v', 1).pack('vvVvv', 0x0112, 3, 1, 6, 0).pack('V', 0);
    $ruta = (string) tempnam(sys_get_temp_dir(), 'giro');
    file_put_contents($ruta, substr($jpg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpg, 2));
    [$ancho, $alto] = getimagesizefromstring((string) FotoLiviana::de(new UploadedFile($ruta, 'a.jpg', 'image/jpeg', null, true)));
    expect([$ancho, $alto])->toBe([200, 400]);
});

it('recuerda la cuota a quien debe y no a quien está al día; el saldo solo si lo prenden', function () {
    $c = conRecaudo();
    $ana = quienPaga($c, '1', '101');
    $beto = quienPaga($c, '1', '102');
    debe($c, '1', '101', 90000);
    debe($c, '1', '102', 0, nuevo: false);
    ComplexPaymentSetting::create(['complex_id' => $c->id, 'due_day' => 31]);
    $enviar = function (string $cuando) {
        Carbon::setTestNow($cuando);
        Queue::fake();
        app(AlertasDelConjunto::class)->enviar();

        return Queue::pushed(AvisarAlConjunto::class, fn ($j) => in_array($j->tipo, ['cuota_por_vencer', 'cartera_actualizada'], true))->map(fn ($j) => [$j->tipo, $j->vecinos])->all();
    };
    // Febrero no tiene 31: vence el 28.
    expect($enviar('2027-02-24 10:00:00'))->toBe([])
        ->and($enviar('2027-02-25 10:00:00'))->toBe([['cuota_por_vencer', [(int) $ana->getKey()]]])
        ->and($enviar('2027-02-25 11:00:00'))->toBe([])
        ->and($enviar('2027-03-05 10:00:00'))->toBe([]);
    Sanctum::actingAs($c->dueno);
    $this->putJson('/v1/conjunto/configuracion/alertas/saldo', ['is_on' => true, 'numbers' => [5], 'sends_at' => '09:00'])->assertOk();
    expect($enviar('2027-03-05 11:00:00'))->toBe([['cartera_actualizada', [(int) $ana->getKey()]]]);
});

it('no se prende sin la cartera', function () {
    $c = conRecaudo();
    app(ModulosDelConjunto::class)->cambiar($c->id, 'cartera', false, (int) $c->dueno->getKey());
    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/recaudo')->assertForbidden();
    Sanctum::actingAs(Personas::con(4));
    $this->putJson("/v1/admin/complexes/{$c->id}/modulos", ['module' => 'recaudo', 'enabled' => true])
        ->assertStatus(409)->assertJsonPath('message', 'Prende primero Cartera.');
});
