<?php

declare(strict_types=1);

use App\Jobs\AvisarAlConjunto;
use App\Jobs\ProcesarCartera;
use App\Models\Conjunto\ComplexBalanceSheet;
use App\Models\Conjunto\ComplexBalanceUpload;
use App\Models\Conjunto\ComplexCensus;
use App\Services\Conjuntos\CarteraDelConjunto;
use App\Services\Conjuntos\CensoDelConjunto;
use App\Services\Conjuntos\ModulosDelConjunto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\V3\Conjuntos\Conjunto;

// La cartera: histórico de cortes, un solo vigente y cada apartamento ve solo lo suyo.
beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
});

function conCartera(): Conjunto
{
    $c = Conjunto::armar();
    foreach (['censo', 'cartera'] as $m) {
        app(ModulosDelConjunto::class)->cambiar($c->id, $m, true, (int) $c->dueno->getKey());
    }
    Sanctum::actingAs($c->dueno);

    return $c;
}

/** @param  list<list<mixed>>  $filas */
function excelDeCartera(array $filas, array $titulos = ['Torre', 'Apartamento', 'Concepto', 'Periodo', 'Saldo']): UploadedFile
{
    $libro = new Spreadsheet;
    $libro->getActiveSheet()->fromArray([$titulos, ...$filas], null, 'A1', true);
    $ruta = tempnam(sys_get_temp_dir(), 'cartera').'.xlsx';
    (new Xlsx($libro))->save($ruta);

    return new UploadedFile($ruta, 'cartera dic.xlsx', null, null, true);
}

// Lo que haría el trabajador de la cola, sin esperarlo.
function subirCartera(UploadedFile $archivo, array $datos = ['corte' => '2026-12-01']): array
{
    $id = test()->post('/v1/conjunto/cartera', ['archivo' => $archivo] + $datos, ['Accept' => 'application/json'])->assertStatus(202)
        ->assertJsonPath('data.estado', 'procesando')->json('data.id');
    (new ProcesarCartera($id))->handle(app(CarteraDelConjunto::class));

    return test()->getJson("/v1/conjunto/cartera/cargas/{$id}")->assertOk()->json('data');
}

function esPropietario(Conjunto $c, string $torre, string $apto, string $tenencia = 'propietario', bool $revisado = true)
{
    Sanctum::actingAs($quien = $c->vecino($torre, $apto));
    test()->putJson('/v1/mi-conjunto/censo', ['tenure' => $tenencia, 'vehicles' => [], 'pets' => []])->assertOk();
    if ($revisado) {
        app(CensoDelConjunto::class)->revisa($c->id, (int) ComplexCensus::where('complex_id', $c->id)->latest('id')->value('id'), (int) $c->dueno->getKey(), null);
    }

    return $quien;
}

it('sube lo bueno, señala cada fila mala con su motivo, avisa y no deja el archivo guardado', function () {
    $c = conCartera();
    $carga = subirCartera(excelDeCartera([
        [1, 101, 'Administración', 'dic 2026', '$ 250.000'],
        [1, 102, 'Administración', '2026-12', 250000],
        [null, null, null, null, null],
        [1, 102, 'administración', '12/2026', 90000],
        [99, 101, 'Administración', '2026-12', 1000],
        [1, 103, 'Administración', 'ayer', 1000],
        [1, 103, 'Administración', '2026-12', 'mucho'],
        [1, 103, 'Administración', '2026-12', '=1+1'],
        [1, 103, '', '2026-12', 5],
    ]));
    expect($carga)->toMatchArray(['estado' => 'lista', 'cargadas' => 2, 'por_corregir' => 6])
        ->and(array_column($carga['errores'], 'fila'))->toBe([5, 6, 7, 8, 9, 10])
        ->and($carga['errores'][0]['motivo'])->toContain('igual a la fila 3')
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and(ComplexBalanceUpload::find($carga['id'])->path)->toBeNull();
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'cartera_cargada' && $j->vecinos === [(int) $c->dueno->getKey()]
        && $j->mensaje === 'Se cargaron 2 filas y 6 quedaron por corregir.');
    $this->getJson('/v1/conjunto/cartera')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('corte.fecha', '2026-12-01')
        ->assertJsonPath('totales.total', 500000)->assertJsonPath('carga.por_corregir', 6);

    // El Excel de las malas vuelve con su motivo, y se puede subir corregido al mismo corte.
    $ruta = $this->get("/v1/conjunto/cartera/cargas/{$carga['id']}/por-corregir")->assertOk()->baseResponse->getFile()->getPathname();
    $hoja = IOFactory::load($ruta)->getActiveSheet()->toArray();
    expect($hoja[0])->toBe(['Torre', 'Apartamento', 'Concepto', 'Periodo', 'Saldo', 'Fila', 'Motivo'])->and($hoja)->toHaveCount(7);
    subirCartera(excelDeCartera([[1, 103, 'Administración', '2026-12', 70000], [1, 101, 'ADMINISTRACIÓN', '2026-12', 200000]]), ['agregar' => '1']);
    $this->getJson('/v1/conjunto/cartera')->assertJsonCount(3, 'data')->assertJsonPath('totales.total', 520000)->assertJsonPath('data.0.total', 200000);
    expect(ComplexBalanceSheet::where('complex_id', $c->id)->count())->toBe(1)
        ->and(ComplexBalanceUpload::find($carga['id'])->errors)->toBe([]);
});

it('un archivo dañado, sin columnas o sin filas buenas no cambia nada', function () {
    $c = conCartera();
    subirCartera(excelDeCartera([[1, 101, 'Administración', '2026-11', 100]]));
    $danado = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
    file_put_contents($danado, 'no soy un excel');
    foreach ([
        [new UploadedFile($danado, 'malo.xlsx', null, null, true), 'No pudimos leer el archivo'],
        [excelDeCartera([[1, 101, 5]], ['Torre', 'Apartamento', 'Saldo']), 'Falta la columna'],
        [excelDeCartera([[1, 101, 'Administración', '2026-12', 'x']]), 'Ninguna fila sirvió'],
    ] as [$archivo, $mensaje]) {
        $carga = subirCartera($archivo);
        expect($carga['estado'])->toBe('fallida')->and($carga['mensaje'])->toContain($mensaje)->and(Storage::disk('local')->allFiles())->toBe([]);
    }
    expect(ComplexBalanceSheet::where('complex_id', $c->id)->count())->toBe(1);
    $this->getJson('/v1/conjunto/cartera')->assertJsonPath('totales.total', 100);
    $this->post('/v1/conjunto/cartera', ['archivo' => excelDeCartera([]), 'corte' => now()->addDays(2)->toDateString()], ['Accept' => 'application/json'])->assertStatus(422);
    $this->post('/v1/conjunto/cartera', ['archivo' => excelDeCartera([])], ['Accept' => 'application/json'])->assertStatus(422);
});

it('cada corte queda en el histórico, siempre hay uno solo vigente y se puede volver a uno anterior', function () {
    $c = conCartera();
    $this->post('/v1/conjunto/cartera', ['archivo' => excelDeCartera([]), 'agregar' => '1'], ['Accept' => 'application/json'])->assertStatus(409);
    subirCartera(excelDeCartera([[1, 101, 'Administración', '2026-11', 100]]), ['corte' => '2026-11-30']);
    subirCartera(excelDeCartera([[1, 101, 'Administración', '2026-12', 999]]), ['corte' => '2026-12-30']);
    $cortes = $this->getJson('/v1/conjunto/cartera/cortes')->assertOk()->assertJsonCount(2, 'data')->json('data');
    expect(array_column($cortes, 'vigente'))->toBe([true, false])->and($cortes[1])->toMatchArray(['origen' => 'excel', 'apartamentos' => 1, 'por' => $c->dueno->name]);

    $viejo = $cortes[1]['id'];
    $this->getJson("/v1/conjunto/cartera?corte={$viejo}")->assertJsonPath('totales.total', 100)->assertJsonPath('corte.vigente', false);
    $renglon = $this->getJson("/v1/conjunto/cartera?corte={$viejo}")->json('data.0.items.0.id');
    $this->postJson("/v1/conjunto/cartera/renglones/{$renglon}/quitar")->assertNotFound();
    $this->postJson("/v1/conjunto/cartera/cortes/{$viejo}/usar")->assertOk();
    $this->getJson('/v1/conjunto/cartera')->assertJsonPath('corte.id', $viejo)->assertJsonPath('totales.total', 100);

    $this->postJson('/v1/conjunto/cartera/cortes', ['corte' => '2026-12-30', 'copiar' => true])->assertCreated();
    $this->getJson('/v1/conjunto/cartera')->assertJsonPath('corte.origen', 'manual')->assertJsonPath('totales.total', 100);
    expect(ComplexBalanceSheet::where('complex_id', $c->id)->where('is_current', true)->count())->toBe(1);
    $this->deleteJson('/v1/conjunto/cartera')->assertOk();
    $this->getJson('/v1/conjunto/cartera')->assertJsonPath('corte', null)->assertJsonCount(0, 'data');
    $this->getJson('/v1/conjunto/cartera/cortes')->assertJsonCount(3, 'data');
    // La base tampoco deja dos vigentes.
    $dos = fn () => DB::transaction(fn () => DB::table('complex_balance_sheets')->where('complex_id', $c->id)->update(['is_current' => true]));
    expect($dos)->toThrow(PDOException::class);
});

it('a mano se agrega, se corrige y se quita sin borrar, y no deja repetir', function () {
    $c = conCartera();
    $fila = ['torre' => '1', 'apartamento' => '101', 'concepto' => 'Administración', 'periodo' => '2026-12', 'saldo' => 250000];
    $this->postJson('/v1/conjunto/cartera/renglones', $fila)->assertCreated();
    $this->postJson('/v1/conjunto/cartera/renglones', ['concepto' => 'administración'] + $fila)->assertStatus(409);
    $this->postJson('/v1/conjunto/cartera/renglones', ['torre' => '99'] + $fila)->assertStatus(409);
    $this->postJson('/v1/conjunto/cartera/renglones', ['saldo' => -1] + $fila)->assertStatus(422);
    $id = $this->getJson('/v1/conjunto/cartera')->assertJsonPath('corte.origen', 'manual')->json('data.0.items.0.id');

    $this->putJson("/v1/conjunto/cartera/renglones/{$id}", ['concepto' => 'Administración', 'periodo' => '2026-12', 'saldo' => 0])->assertOk();
    $this->getJson('/v1/conjunto/cartera?saldo=con')->assertJsonCount(0, 'data');
    Sanctum::actingAs(conCartera()->dueno);
    $this->putJson("/v1/conjunto/cartera/renglones/{$id}", ['concepto' => 'X', 'periodo' => '2026-12', 'saldo' => 5])->assertNotFound();
    Sanctum::actingAs($c->dueno);
    $this->postJson("/v1/conjunto/cartera/renglones/{$id}/quitar")->assertOk();
    $this->getJson('/v1/conjunto/cartera')->assertJsonCount(0, 'data');
    expect(DB::table('complex_balances')->where('id', $id)->whereNotNull('ended_at')->exists())->toBeTrue();
    $this->postJson('/v1/conjunto/cartera/renglones', $fila)->assertCreated();
});

it('la ve el propietario ya revisado, solo lo suyo; los demás no, salvo que la administración lo permita', function () {
    $c = conCartera();
    subirCartera(excelDeCartera([[1, 101, 'Administración', '2026-12', 111], [1, 102, 'Administración', '2026-12', 222], [1, 103, 'Administración', '2026-12', 333]]));
    $duena = esPropietario($c, '1', '101');
    $dice = esPropietario($c, '1', '102', revisado: false);
    $arrienda = esPropietario($c, '1', '103', 'arrendatario');

    Sanctum::actingAs($duena);
    $this->getJson('/v1/mi-conjunto/cartera')->assertOk()->assertJsonPath('data.total', 111)->assertJsonPath('data.reportado', true)->assertJsonCount(1, 'data.items');
    foreach ([$dice, $arrienda] as $no) {
        Sanctum::actingAs($no);
        $this->getJson('/v1/mi-conjunto/cartera')->assertOk()->assertJsonPath('data.puede_verla', false)->assertJsonCount(0, 'data.items')->assertJsonPath('data.total', 0);
        $this->getJson('/v1/conjunto/cartera')->assertForbidden();
    }

    Sanctum::actingAs($c->dueno);
    subirCartera(excelDeCartera([[1, 101, 'Administración', '2026-12', 1], [1, 102, 'Administración', '2026-12', 2]]));
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'cartera_actualizada' && $j->vecinos === [(int) $duena->getKey()] && ! preg_match('/\d/', $j->mensaje));
    $this->putJson('/v1/conjunto/cartera/ajustes', ['arrendatarios_la_ven' => true])->assertOk();
    Sanctum::actingAs($arrienda);
    $this->getJson('/v1/mi-conjunto/cartera')->assertJsonPath('data.puede_verla', true)->assertJsonPath('data.reportado', false);
});

it('quien llega después de la revisión no la ve, ni la ve nadie si cambió el censo', function () {
    $c = conCartera();
    subirCartera(excelDeCartera([[1, 101, 'Administración', '2026-12', 111]]));
    $duena = esPropietario($c, '1', '101');
    $this->travel(1)->days();
    Sanctum::actingAs($c->vecino('1', '101'));
    $this->getJson('/v1/mi-conjunto/cartera')->assertJsonPath('data.puede_verla', false);
    Sanctum::actingAs($duena);
    $this->getJson('/v1/mi-conjunto/cartera')->assertJsonPath('data.puede_verla', true);
    foreach (['arrendatario', 'propietario'] as $t) {
        $this->putJson('/v1/mi-conjunto/censo', ['tenure' => $t, 'vehicles' => [], 'pets' => []])->assertOk();
        $this->getJson('/v1/mi-conjunto/cartera')->assertJsonPath('data.puede_verla', false);
    }
});

it('el celador y otro conjunto no llegan a nada, y sin módulo no responde', function () {
    $c = conCartera();
    $carga = subirCartera(excelDeCartera([[1, 101, 'Administración', '2026-12', 111]]));
    $corte = $this->getJson('/v1/conjunto/cartera')->json('corte.id');
    Sanctum::actingAs($c->celador);
    foreach (['', '/plantilla', '/cortes', "/cargas/{$carga['id']}"] as $r) {
        $this->getJson("/v1/conjunto/cartera{$r}")->assertForbidden();
    }
    $this->postJson('/v1/conjunto/cartera/renglones', [])->assertForbidden();
    Sanctum::actingAs(conCartera()->dueno);
    $this->getJson("/v1/conjunto/cartera?corte={$corte}")->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('corte', null);
    $this->getJson("/v1/conjunto/cartera/cargas/{$carga['id']}")->assertNotFound();
    $this->postJson("/v1/conjunto/cartera/cortes/{$corte}/usar")->assertNotFound();
    Sanctum::actingAs(Conjunto::armar()->dueno);
    $this->getJson('/v1/conjunto/cartera')->assertForbidden()->assertJsonPath('reason', 'modulo_apagado');
});

it('la plantilla trae la primera hoja vacía, y una carga interrumpida se dice', function () {
    $c = conCartera();
    $ruta = $this->get('/v1/conjunto/cartera/plantilla')->assertOk()->baseResponse->getFile()->getPathname();
    expect(IOFactory::load($ruta)->getSheet(0)->toArray())->toBe([['Torre', 'Apartamento', 'Concepto', 'Periodo', 'Saldo']]);
    $id = $this->post('/v1/conjunto/cartera', ['archivo' => excelDeCartera([[1, 101, 'A', '2026-12', 1]]), 'corte' => '2026-12-01'], ['Accept' => 'application/json'])->json('data.id');
    Queue::assertPushed(ProcesarCartera::class, fn ($j) => $j->cargaId === $id);
    $this->travel(16)->minutes();
    $this->getJson("/v1/conjunto/cartera/cargas/{$id}")->assertJsonPath('data.estado', 'fallida');
    (new ProcesarCartera($id))->failed(new RuntimeException('x'));
    expect(ComplexBalanceUpload::find($id)->status)->toBe('fallida')->and(Storage::disk('local')->allFiles())->toBe([]);
});
