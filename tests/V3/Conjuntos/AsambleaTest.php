<?php

declare(strict_types=1);

use App\Jobs\AvisarAlConjunto;
use App\Jobs\ProcesarCoeficientes;
use App\Models\Conjunto\ComplexAssembly;
use App\Models\User;
use App\Services\Conjuntos\AlertasDelConjunto;
use App\Services\Conjuntos\AsambleaDelConjunto;
use App\Services\Conjuntos\CoeficientesDelConjunto;
use App\Services\Conjuntos\ModulosDelConjunto;
use App\Services\FotosDeCasos;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\V3\Conjuntos\Conjunto;

// Cuatro apartamentos: 101 pesa 40, 102 pesa 25, 103 pesa 15 y 104 pesa 20.
beforeEach(function () {
    Queue::fake();
    config(['filesystems.disks.r2.key' => 'prueba']);
    Storage::fake('r2');
    Storage::fake('local');
    Carbon::setTestNow('2027-03-10 10:00:00');
});
afterEach(fn () => Carbon::setTestNow());

/** @return array{0: Conjunto, 1: array<string, User>} */
function conAsamblea(): array
{
    $c = Conjunto::armar();
    foreach (['censo', 'cartera', 'asamblea'] as $m) {
        app(ModulosDelConjunto::class)->cambiar($c->id, $m, true, (int) $c->dueno->getKey());
    }
    $duenos = [];
    foreach (['101' => 40, '102' => 25, '103' => 15, '104' => 20] as $apto => $peso) {
        $duenos[$apto] = esDueno($c, $c->vecino('1', (string) $apto));
        app(CoeficientesDelConjunto::class)->poner($c->id, (int) $c->dueno->getKey(), ['tower' => '1', 'apartment' => (string) $apto, 'coefficient' => $peso]);
    }
    Sanctum::actingAs($c->dueno);

    return [$c, $duenos];
}

function esDueno(Conjunto $c, User $v): User
{
    DB::table('complex_censuses')->insert(['complex_id' => $c->id, 'complex_unit_id' => aptoDe($v), 'tenure' => 'propietario', 'status' => 'revisado', 'submitted_at' => now(), 'reviewed_at' => now(), 'owner_verified_at' => now()->addMinute()]);

    return $v;
}

function aptoDe(User $v): int
{
    return Conjunto::residencias($v)[0]['unidad'];
}

function citacion(array $mas = []): array
{
    return $mas + ['title' => 'Asamblea ordinaria 2027', 'kind' => 'ordinaria', 'mode' => 'mixta', 'starts_at' => '2027-03-27 09:00', 'place' => 'Salón social', 'link' => 'https://meet.google.com/abc', 'agenda' => "Informe del año\nPresupuesto 2027"];
}

function citada(array $mas = []): int
{
    return (int) test()->post('/v1/conjunto/asambleas', citacion($mas), ['Accept' => 'application/json'])->assertCreated()->json('id');
}

function empezada(): int
{
    $id = citada();
    Carbon::setTestNow('2027-03-27 08:55:00');
    test()->postJson("/v1/conjunto/asambleas/{$id}/empezar")->assertOk();

    return $id;
}

function llegan(int $id, array $aptos): void
{
    foreach ($aptos as $a) {
        test()->postJson("/v1/conjunto/asambleas/{$id}/asistencia", ['tower' => 'Torre 1', 'apartment' => (string) $a, 'present' => true, 'representative' => "Dueño {$a}"])->assertOk();
    }
}

function votacion(int $id, array $mas = []): int
{
    $v = (int) test()->postJson("/v1/conjunto/asambleas/{$id}/votaciones", $mas + ['text' => '¿Aprueban el presupuesto?', 'kind' => 'si_no', 'basis' => 'coeficiente', 'is_secret' => false, 'threshold' => 50, 'threshold_of' => 'presentes'])->assertCreated()->json('id');
    test()->postJson("/v1/conjunto/asambleas/{$id}/votaciones/{$v}/abrir")->assertOk();

    return $v;
}

function vota(User $quien, int $id, int $v, int $opcion, ?int $unidad = null)
{
    Sanctum::actingAs($quien);

    return test()->postJson("/v1/mi-conjunto/asambleas/{$id}/votaciones/{$v}/voto", ['unit_id' => $unidad ?? aptoDe($quien), 'option' => $opcion]);
}

function resultado(Conjunto $c, int $id, int $v): array
{
    Sanctum::actingAs($c->dueno);
    test()->postJson("/v1/conjunto/asambleas/{$id}/votaciones/{$v}/cerrar")->assertOk();

    return collect(test()->getJson("/v1/conjunto/asambleas/{$id}")->json('data.votaciones'))->firstWhere('id', $v)['result'];
}

it('cuenta el quórum por coeficiente: la mitad exacta no alcanza', function () {
    [$c, $d] = conAsamblea();
    $id = empezada();
    $q = fn () => $this->getJson("/v1/conjunto/asambleas/{$id}")->assertOk()->json('data.quorum');
    expect($q()['hay'])->toBeFalse();
    llegan($id, ['102', '103']);
    expect($q())->toMatchArray(['presentes' => 2, 'apartamentos' => 4, 'hay' => false])->and((float) $q()['porcentaje'])->toBe(40.0);
    $v = $this->postJson("/v1/conjunto/asambleas/{$id}/votaciones", ['text' => 'x', 'kind' => 'si_no', 'basis' => 'coeficiente', 'is_secret' => false, 'threshold' => 50, 'threshold_of' => 'presentes'])->json('id');
    $this->postJson("/v1/conjunto/asambleas/{$id}/votaciones/{$v}/abrir")->assertStatus(409)->assertJsonFragment(['message' => 'Aún no hay quórum. Sin quórum no se puede votar.']);

    // El dueño del 104 se marca desde su app: 60 %.
    Sanctum::actingAs($d['104']);
    $this->postJson("/v1/mi-conjunto/asambleas/{$id}/llegada", ['unit_id' => aptoDe($d['104'])])->assertOk();
    $this->postJson("/v1/mi-conjunto/asambleas/{$id}/llegada", ['unit_id' => aptoDe($d['101'])])->assertStatus(409);
    Sanctum::actingAs($c->dueno);
    expect((float) $q()['porcentaje'])->toBe(60.0)->and($q()['hay'])->toBeTrue();

    // Cambiar un coeficiente con la asamblea andando no mueve lo ya contado.
    $this->putJson('/v1/conjunto/coeficientes', ['tower' => '1', 'apartment' => '104', 'coefficient' => 1])->assertOk();
    expect((float) $q()['porcentaje'])->toBe(60.0);
    $this->postJson("/v1/conjunto/asambleas/{$id}/asistencia", ['tower' => '1', 'apartment' => '104', 'present' => false])->assertOk();
    expect($q()['hay'])->toBeFalse()
        ->and(AsambleaDelConjunto::alcanza(50.0, 50.0))->toBeFalse()->and(AsambleaDelConjunto::alcanza(70.0, 70.0))->toBeTrue();
});

it('por coeficiente gana quien pesa más, y por apartamento quien suma más votos', function () {
    [$c, $d] = conAsamblea();
    $id = empezada();
    llegan($id, ['101', '102', '103']);
    // 101 dice sí (40); 102 y 103 dicen no (25 y 15). Presentes: 80.
    foreach (['coeficiente' => [50.0, 50.0, false], 'apartamento' => [33.3333, 66.6667, false]] as $base => [$si, $no, $pasa]) {
        Sanctum::actingAs($c->dueno);
        $v = votacion($id, ['basis' => $base]);
        vota($d['101'], $id, $v, 0)->assertOk();
        vota($d['102'], $id, $v, 1)->assertOk();
        vota($d['103'], $id, $v, 1)->assertOk();
        $r = resultado($c, $id, $v);
        expect((float) $r['opciones'][0]['percent'])->toBe($si)->and((float) $r['opciones'][1]['percent'])->toBe($no)->and($r['aprobada'])->toBe($pasa)->and($r['votaron'])->toBe(3);
    }
    // Calificada del 70 % de todo el conjunto: 101 + 102 = 65 no llega.
    $v = votacion($id, ['threshold' => 70, 'threshold_of' => 'todos']);
    vota($d['101'], $id, $v, 0)->assertOk();
    vota($d['102'], $id, $v, 0)->assertOk();
    expect(resultado($c, $id, $v)['aprobada'])->toBeFalse();
    // Entre opciones, un empate no tiene ganadora.
    $v = votacion($id, ['kind' => 'opciones', 'options' => ['Ana', 'Luis'], 'basis' => 'apartamento', 'threshold' => 1]);
    vota($d['101'], $id, $v, 0)->assertOk();
    vota($d['102'], $id, $v, 1)->assertOk();
    expect(resultado($c, $id, $v)['ganadora'])->toBeNull();
    $v = votacion($id, ['kind' => 'opciones', 'options' => ['Ana', 'Luis'], 'threshold' => 1]);
    vota($d['101'], $id, $v, 0)->assertOk();
    vota($d['102'], $id, $v, 1)->assertOk();
    expect(resultado($c, $id, $v)['ganadora'])->toBe('Ana');
});

it('un apartamento vota una sola vez, aunque voten el dueño y su apoderado', function () {
    [$c, $d] = conAsamblea();
    $id = citada();
    Sanctum::actingAs($d['101']);
    $poder = ['name' => 'Beatriz Ríos', 'document' => '52.123.456', 'email' => $d['102']->email];
    $this->postJson("/v1/mi-conjunto/asambleas/{$id}/poder", $poder)->assertOk();
    $this->postJson("/v1/mi-conjunto/asambleas/{$id}/poder", $poder)->assertStatus(409);
    // Sin aprobar, la apoderada aún no representa al 101.
    Sanctum::actingAs($d['102']);
    expect($this->getJson("/v1/mi-conjunto/asambleas/{$id}")->json('data.apartamentos'))->toHaveCount(1);
    Sanctum::actingAs($c->dueno);
    $p = $this->getJson("/v1/conjunto/asambleas/{$id}")->json('data.poderes.0');
    expect($p)->toMatchArray(['name' => 'Beatriz Ríos', 'document' => '52123456', 'status' => 'por_aprobar', 'vota_desde_la_app' => true]);
    $this->postJson("/v1/conjunto/asambleas/{$id}/poderes/{$p['id']}", ['aprobar' => true])->assertOk();

    Carbon::setTestNow('2027-03-27 08:55:00');
    $this->postJson("/v1/conjunto/asambleas/{$id}/empezar")->assertOk();
    llegan($id, ['101', '102']);
    $v = votacion($id);
    vota($d['102'], $id, $v, 0, aptoDe($d['101']))->assertOk();
    vota($d['101'], $id, $v, 1)->assertStatus(409)->assertJsonFragment(['message' => 'Ese apartamento ya votó. El voto no se cambia.']);
    vota($d['102'], $id, $v, 0)->assertOk();
    // Nadie vota por el apartamento de otro sin poder.
    vota($d['103'], $id, $v, 0, aptoDe($d['101']))->assertStatus(409);
    $r = resultado($c, $id, $v);
    expect($r['votaron'])->toBe(2)->and((float) $r['opciones'][0]['weight'])->toBe(65.0)->and($r['aprobada'])->toBeTrue();
    vota($d['103'], $id, $v, 0)->assertStatus(409);
});

it('el tope de poderes por persona se respeta y un poder se puede rechazar o retirar', function () {
    [$c, $d] = conAsamblea();
    $this->putJson('/v1/conjunto/asambleas/ajustes', ['quorum_percent' => 50, 'proxies_per_person' => 1, 'notice_days' => 15, 'debtors_vote' => true])->assertOk();
    $id = citada();
    foreach (['101', '102'] as $a) {
        Sanctum::actingAs($d[$a]);
        $this->postJson("/v1/mi-conjunto/asambleas/{$id}/poder", ['name' => 'Carlos Peña', 'document' => '79555111'])->assertOk();
    }
    Sanctum::actingAs($c->dueno);
    [$uno, $dos] = $this->getJson("/v1/conjunto/asambleas/{$id}")->json('data.poderes');
    expect($uno['vota_desde_la_app'])->toBeFalse();
    $this->postJson("/v1/conjunto/asambleas/{$id}/poderes/{$uno['id']}", ['aprobar' => true])->assertOk();
    $this->postJson("/v1/conjunto/asambleas/{$id}/poderes/{$dos['id']}", ['aprobar' => true])->assertStatus(409);
    $this->postJson("/v1/conjunto/asambleas/{$id}/poderes/{$dos['id']}", ['aprobar' => false])->assertStatus(422);
    $this->postJson("/v1/conjunto/asambleas/{$id}/poderes/{$dos['id']}", ['aprobar' => false, 'motivo' => 'Ya tiene otro poder'])->assertOk();
    Sanctum::actingAs($d['102']);
    expect($this->getJson("/v1/mi-conjunto/asambleas/{$id}")->json('data.apartamentos.0.poder'))->toMatchArray(['status' => 'rechazado', 'decision_note' => 'Ya tiene otro poder']);
    Sanctum::actingAs($d['101']);
    $this->postJson("/v1/mi-conjunto/asambleas/{$id}/poder/retirar")->assertOk();
    $this->postJson("/v1/mi-conjunto/asambleas/{$id}/poder/retirar")->assertStatus(409);
});

it('en una secreta nada relaciona el voto con el apartamento', function () {
    [$c, $d] = conAsamblea();
    $id = empezada();
    llegan($id, ['101', '102', '103']);
    $v = votacion($id, ['is_secret' => true, 'text' => 'Consejo']);
    $this->postJson("/v1/conjunto/asambleas/{$id}/votaciones/{$v}/votos", ['unit_id' => aptoDe($d['101']), 'option' => 0])->assertStatus(409);
    $antes = DB::table('audit.audits')->count();
    $r = vota($d['101'], $id, $v, 1)->assertOk();
    expect($r->json())->toBe(['message' => 'Tu voto quedó guardado.']);
    vota($d['102'], $id, $v, 0)->assertOk();
    vota($d['103'], $id, $v, 0)->assertOk();

    // Ni la base, ni la auditoría, ni los avisos.
    expect(DB::table('complex_assembly_votes')->where('question_id', $v)->whereNotNull('option_index')->count())->toBe(0)
        ->and(DB::table('audit.audits')->count())->toBe($antes)
        ->and(fn () => DB::transaction(fn () => DB::table('complex_assembly_votes')->where('question_id', $v)->update(['option_index' => 1])))->toThrow(QueryException::class);
    // Mientras está abierta solo se sabe cuántos van.
    Sanctum::actingAs($d['101']);
    $suya = $this->getJson("/v1/mi-conjunto/asambleas/{$id}")->assertOk()->json('data.votaciones.0');
    expect($suya['votaron'])->toBe(3)->and($suya['result'])->toBeNull()->and($suya['ya_votaron'])->toBe([aptoDe($d['101'])]);
    Sanctum::actingAs($c->dueno);
    $lista = $this->getJson("/v1/conjunto/asambleas/{$id}")->json('data.votaciones.0');
    expect($lista['result'])->toBeNull()->and($lista)->not->toHaveKey('ya_votaron');
    expect(array_column(resultado($c, $id, $v)['opciones'], 'votes'))->toBe([2, 1, 0]);
});

it('quien está en mora vota de fábrica, y deja de votar si el conjunto lo decide', function () {
    [$c, $d] = conAsamblea();
    $this->postJson('/v1/conjunto/cartera/cortes', ['corte' => '2027-03-01', 'copiar' => false])->assertCreated();
    $this->postJson('/v1/conjunto/cartera/renglones', ['torre' => '1', 'apartamento' => '101', 'concepto' => 'Administración', 'periodo' => '2027-02', 'saldo' => 100])->assertCreated();
    $this->putJson('/v1/conjunto/asambleas/ajustes', ['quorum_percent' => 50, 'proxies_per_person' => null, 'notice_days' => 15, 'debtors_vote' => false])->assertOk();
    $id = empezada();
    llegan($id, ['101', '102']);
    $v = votacion($id);
    vota($d['101'], $id, $v, 0)->assertStatus(409);
    vota($d['102'], $id, $v, 0)->assertOk();
    $r = resultado($c, $id, $v);
    // Cuenta para el quórum, no para la mayoría.
    expect((float) $r['opciones'][0]['percent'])->toBe(100.0)->and($r['podian'])->toBe(1);
});

it('la administración anota el voto de quien está en la sala sin la app', function () {
    [$c, $d] = conAsamblea();
    $id = empezada();
    llegan($id, ['101', '102']);
    $v = votacion($id);
    $votos = "/v1/conjunto/asambleas/{$id}/votaciones/{$v}/votos";
    $this->postJson($votos, ['unit_id' => aptoDe($d['101']), 'option' => 0])->assertOk();
    $this->postJson($votos, ['unit_id' => aptoDe($d['101']), 'option' => 1])->assertStatus(409);
    $this->postJson($votos, ['unit_id' => aptoDe($d['103']), 'option' => 1])->assertStatus(409);
    $this->postJson($votos, ['unit_id' => aptoDe($d['102']), 'option' => 7])->assertStatus(409);
    $this->postJson("/v1/conjunto/asambleas/{$id}/terminar")->assertStatus(409);
    expect(resultado($c, $id, $v)['votaron'])->toBe(1);
});

it('no se cruzan conjuntos, ni entra quien no es dueño, ni portería', function () {
    [$c, $d] = conAsamblea();
    $arrienda = $c->vecino('2', '201');
    $id = citada();
    Sanctum::actingAs($arrienda);
    $ve = $this->getJson("/v1/mi-conjunto/asambleas/{$id}")->assertOk()->json('data');
    expect($ve['participo'])->toBeFalse()->and($ve['link'])->toBeNull()->and($ve['title'])->toBe('Asamblea ordinaria 2027');
    $this->postJson("/v1/mi-conjunto/asambleas/{$id}/asistencia", ['unit_id' => aptoDe($arrienda), 'va' => true])->assertStatus(409);
    $this->postJson("/v1/mi-conjunto/asambleas/{$id}/poder", ['name' => 'Otra persona', 'document' => '12345678'])->assertStatus(409);
    Sanctum::actingAs($d['101']);
    $this->postJson("/v1/mi-conjunto/asambleas/{$id}/asistencia", ['unit_id' => aptoDe($d['101']), 'va' => true])->assertOk();
    Sanctum::actingAs($c->celador);
    $this->getJson('/v1/conjunto/asambleas')->assertForbidden();
    $this->getJson('/v1/conjunto/coeficientes')->assertForbidden();
    [$otro, $deOtro] = conAsamblea();
    $this->getJson("/v1/conjunto/asambleas/{$id}")->assertNotFound();
    $this->postJson("/v1/conjunto/asambleas/{$id}/cancelar", ['motivo' => 'No es mía'])->assertNotFound();
    $this->getJson("/v1/conjunto/asambleas/{$id}/apartamentos")->assertNotFound();
    Sanctum::actingAs($deOtro['101']);
    $this->getJson("/v1/mi-conjunto/asambleas/{$id}")->assertNotFound();
    app(ModulosDelConjunto::class)->cambiar($otro->id, 'censo', false, (int) $otro->dueno->getKey());
    $this->getJson('/v1/mi-conjunto/asambleas')->assertForbidden()->assertJsonFragment(['message' => ModulosDelConjunto::NO_HABILITADO]);
});

it('cita, avisa si hay poco plazo, cambia, cancela y recuerda una sola vez', function () {
    [$c, $d] = conAsamblea();
    $this->post('/v1/conjunto/asambleas', citacion(['mode' => 'virtual', 'link' => 'http://x.co']), ['Accept' => 'application/json'])->assertStatus(422);
    $this->post('/v1/conjunto/asambleas', citacion(['starts_at' => '2027-03-09 09:00']), ['Accept' => 'application/json'])->assertStatus(422);
    $this->post('/v1/conjunto/asambleas', citacion(['starts_at' => '2027-03-20 09:00']), ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('pocos_dias', true);
    $r = $this->post('/v1/conjunto/asambleas', citacion(['documentos' => [UploadedFile::fake()->createWithContent('informe.pdf', "%PDF-1.4\n%%EOF")]]), ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('pocos_dias', false);
    $id = $r->json('id');
    expect($this->getJson("/v1/conjunto/asambleas/{$id}")->json('data.documentos.0.name'))->toBe('informe.pdf');
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'asamblea' && count($j->vecinos) === 4);
    $this->postJson("/v1/conjunto/asambleas/{$id}/empezar")->assertStatus(409);

    Carbon::setTestNow('2027-03-26 09:05:00');
    app(AlertasDelConjunto::class)->enviar();
    app(AlertasDelConjunto::class)->enviar();
    expect(Queue::pushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'asamblea_proxima' && $j->datos['assembly_id'] === $id))->toHaveCount(1);
    $this->putJson("/v1/conjunto/asambleas/{$id}", citacion(['starts_at' => '2027-03-28 09:00']))->assertOk();
    $this->postJson("/v1/conjunto/asambleas/{$id}/cancelar", ['motivo' => 'Se dañó el salón'])->assertOk();
    $this->putJson("/v1/conjunto/asambleas/{$id}", citacion(['starts_at' => '2027-03-29 09:00']))->assertStatus(409);
});

it('el borrador del acta sale en Word y la firmada se publica', function () {
    [$c, $d] = conAsamblea();
    $id = empezada();
    llegan($id, ['101', '102']);
    $v = votacion($id, ['text' => '¿Aprueban <el> gasto & el plan?']);
    vota($d['101'], $id, $v, 0)->assertOk();
    resultado($c, $id, $v);
    $this->get("/v1/conjunto/asambleas/{$id}/acta", ['Accept' => 'application/json'])->assertStatus(409);
    $this->postJson("/v1/conjunto/asambleas/{$id}/terminar")->assertOk();
    $ruta = tempnam(sys_get_temp_dir(), 'acta');
    file_put_contents($ruta, $this->get("/v1/conjunto/asambleas/{$id}/acta")->assertOk()->getContent());
    $zip = new ZipArchive;
    $zip->open($ruta);
    $xml = simplexml_load_string((string) $zip->getFromName('word/document.xml'));
    $texto = strip_tags((string) $zip->getFromName('word/document.xml'));
    $zip->close();
    unlink($ruta);
    expect($xml)->not->toBeFalse()->and(html_entity_decode($texto))->toContain('¿Aprueban <el> gasto & el plan?')->toContain('Dueño 101')->toContain('Resultado: aprobada.')->toContain('65 %');

    foreach (['a.pdf', 'b.pdf'] as $n) {
        $this->post("/v1/conjunto/asambleas/{$id}/acta", ['archivos' => [UploadedFile::fake()->createWithContent($n, "%PDF-1.4\n%%EOF")]], ['Accept' => 'application/json'])->assertOk();
    }
    Sanctum::actingAs($d['103']);
    expect($this->getJson("/v1/mi-conjunto/asambleas/{$id}")->json('data.acta.name'))->toBe('b.pdf');

    // Al año se va la cédula del apoderado; el acta se queda.
    DB::table('complex_assembly_proxies')->insert(['assembly_id' => $id, 'complex_unit_id' => aptoDe($d['103']), 'proxy_name' => 'Ana', 'proxy_document' => '123456', 'status' => 'aprobado']);
    Carbon::setTestNow('2028-04-01 03:00:00');
    expect(app(AsambleaDelConjunto::class)->podar())->toBe(1);
    app(FotosDeCasos::class)->podar();
    expect(DB::table('media_files')->where('entity_type', FotosDeCasos::ACTA)->where('entity_id', $id)->count())->toBe(1)->and(ComplexAssembly::find($id)?->status)->toBe('terminada');
});

it('carga los coeficientes por Excel: lo bueno entra y lo malo se explica', function () {
    [$c] = conAsamblea();
    $subir = function (array $filas) {
        $libro = new Spreadsheet;
        $libro->getActiveSheet()->fromArray([['Torre', 'Apartamento', 'Coeficiente'], ...$filas], null, 'A1', true);
        $ruta = tempnam(sys_get_temp_dir(), 'coef').'.xlsx';
        (new Xlsx($libro))->save($ruta);
        $id = test()->post('/v1/conjunto/coeficientes/cargas', ['archivo' => new UploadedFile($ruta, 'coef.xlsx', null, null, true)], ['Accept' => 'application/json'])->assertStatus(202)->json('data.id');
        (new ProcesarCoeficientes($id))->handle(app(CoeficientesDelConjunto::class));

        return test()->getJson('/v1/conjunto/coeficientes?apartamento=101')->assertOk()->json();
    };
    $r = $subir([['1', '101', '30,5 %'], ['1', '101', '3'], ['1', '102', 'mucho'], ['1', '105', 9.5]]);
    expect($r['carga'])->toMatchArray(['estado' => 'lista', 'cargadas' => 2, 'por_corregir' => 2])->and((float) $r['data'][0]['coefficient'])->toBe(30.5)
        ->and((float) $r['resumen']['suma'])->toBe(100.0)->and($r['resumen']['completo'])->toBeTrue();
    $this->get('/v1/conjunto/coeficientes/cargas/'.$r['carga']['id'].'/por-corregir')->assertOk();
    $this->get('/v1/conjunto/coeficientes/plantilla')->assertOk();
    // La columna con formato de porcentaje llega como 0,4: todo suma 1.
    $r = $subir([['1', '101', 0.4], ['1', '102', 0.6]]);
    expect((float) $r['data'][0]['coefficient'])->toBe(40.0)->and(Storage::disk('local')->allFiles())->toBe([]);
    expect($subir([['1', '101', '-4']])['carga'])->toMatchArray(['estado' => 'fallida', 'cargadas' => 0]);
});
