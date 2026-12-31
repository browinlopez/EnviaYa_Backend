<?php

declare(strict_types=1);

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexPayment;
use App\Services\Conjuntos\AlertasDelConjunto;
use App\Services\Conjuntos\ModulosDelConjunto;
use App\Services\Conjuntos\RecaudoDelConjunto;
use App\Services\FotosDeCasos;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\V3\Conjuntos\Conjunto;

// Lo que entra, lo que sale y lo que se presupuestó. Un mes cerrado no cambia.
beforeEach(function () {
    Queue::fake();
    config(['filesystems.disks.r2.key' => 'prueba']);
    Storage::fake('r2');
    Carbon::setTestNow('2027-03-10 10:00:00');
});
afterEach(fn () => Carbon::setTestNow());

function conCuentas(): Conjunto
{
    $c = Conjunto::armar();
    foreach (['censo', 'cartera', 'recaudo', 'contabilidad'] as $m) {
        app(ModulosDelConjunto::class)->cambiar($c->id, $m, true, (int) $c->dueno->getKey());
    }
    Sanctum::actingAs($c->dueno);

    return $c;
}

function categoria(string $nombre): int
{
    return (int) collect(test()->getJson('/v1/conjunto/contabilidad')->assertOk()->json('categorias'))->firstWhere('name', $nombre)['id'];
}

function movimiento(string $cual, int $valor, string $dia, string $tipo = 'gasto', array $mas = [])
{
    return test()->post('/v1/conjunto/contabilidad', $mas + ['kind' => $tipo, 'category_id' => categoria($cual), 'happened_on' => $dia, 'description' => 'Factura del mes', 'amount' => $valor], ['Accept' => 'application/json']);
}

function resumenDe(string $mes): array
{
    return test()->getJson("/v1/conjunto/contabilidad?mes={$mes}")->assertOk()->json('resumen');
}

it('suma lo anotado y los pagos confirmados, y el informe cuadra con la pantalla', function () {
    $c = conCuentas();
    movimiento('Vigilancia', 700000, '2027-03-02')->assertCreated();
    movimiento('Aseo', 200000, '2027-03-03')->assertCreated();
    movimiento('Intereses', 5000, '2027-03-04', 'ingreso')->assertCreated();
    // Pagado en febrero y confirmado en marzo: entra en marzo.
    app(RecaudoDelConjunto::class)->anotar($c->id, (int) $c->dueno->getKey(), ['tower' => '1', 'apartment' => '101', 'amount' => 1000000, 'paid_on' => '2027-02-27', 'method' => 'efectivo']);
    expect(resumenDe('2027-03'))->toMatchArray([
        'entro' => 1005000, 'salio' => 900000, 'queda' => 105000, 'se_puede_cerrar' => false,
        'ingresos' => [['name' => 'Cuotas de administración', 'total' => 1000000], ['name' => 'Intereses', 'total' => 5000]],
        'gastos' => [['name' => 'Vigilancia', 'total' => 700000], ['name' => 'Aseo', 'total' => 200000]],
    ])->and(resumenDe('2027-02')['entro'])->toEqual(0);

    expect($this->get('/v1/conjunto/contabilidad/informe?mes=2027-03')->assertOk()->getContent())->toStartWith('%PDF');
    $xls = IOFactory::load($this->get('/v1/conjunto/contabilidad/informe?mes=2027-03&formato=xlsx')->assertOk()->baseResponse->getFile()->getPathname());
    expect($xls->getSheetNames())->toBe(['Resumen', 'Movimientos', 'Presupuesto 2027'])
        ->and(collect($xls->getSheet(0)->toArray(null, false, false))->last())->toEqual(['Total', 'Diferencia', 105000])
        ->and($xls->getSheet(1)->getHighestRow())->toBe(4);
});

it('un mes cerrado no admite cambios, y reabrirlo deja quién lo hizo', function () {
    $c = conCuentas();
    $id = movimiento('Aseo', 200000, '2027-02-10')->json('id') ?? (int) DB::table('complex_ledger_entries')->max('id');
    $this->postJson('/v1/conjunto/contabilidad/cierres', ['mes' => '2027-03'])->assertStatus(409);
    $this->postJson('/v1/conjunto/contabilidad/cierres', ['mes' => '2027-02'])->assertOk();
    $this->postJson('/v1/conjunto/contabilidad/cierres', ['mes' => '2027-02'])->assertStatus(409);
    movimiento('Aseo', 1, '2027-02-28')->assertStatus(409);
    $datos = ['category_id' => categoria('Aseo'), 'happened_on' => '2027-03-01', 'description' => 'Otra', 'amount' => 5];
    $this->putJson("/v1/conjunto/contabilidad/{$id}", $datos)->assertStatus(409);
    $this->postJson("/v1/conjunto/contabilidad/{$id}/anular", ['motivo' => 'Estaba mal'])->assertStatus(409);
    // Tampoco se le puede meter uno de otro mes.
    movimiento('Aseo', 300, '2027-03-05')->assertCreated();
    $marzo = (int) DB::table('complex_ledger_entries')->max('id');
    $this->putJson("/v1/conjunto/contabilidad/{$marzo}", ['happened_on' => '2027-02-05'] + $datos)->assertStatus(409);
    expect(resumenDe('2027-02')['salio'])->toEqual(200000);

    $this->postJson('/v1/conjunto/contabilidad/cierres/reabrir', ['mes' => '2027-02'])->assertOk();
    $this->postJson("/v1/conjunto/contabilidad/{$id}/anular", ['motivo' => 'Estaba mal'])->assertOk();
    $this->postJson("/v1/conjunto/contabilidad/{$id}/anular", ['motivo' => 'Estaba mal'])->assertStatus(409);
    expect(resumenDe('2027-02')['salio'])->toEqual(0)
        ->and((int) DB::table('complex_ledger_closings')->value('reopened_by'))->toBe((int) $c->dueno->getKey());
});

it('anular un pago resta en el mes en que se anula, sin tocar el que ya se cerró', function () {
    $c = conCuentas();
    Carbon::setTestNow('2027-02-20 10:00:00');
    $recaudo = app(RecaudoDelConjunto::class);
    $p = $recaudo->anotar($c->id, (int) $c->dueno->getKey(), ['tower' => '1', 'apartment' => '101', 'amount' => 300000, 'paid_on' => '2027-02-20', 'method' => 'efectivo']);
    Carbon::setTestNow('2027-03-10 10:00:00');
    $this->postJson('/v1/conjunto/contabilidad/cierres', ['mes' => '2027-02'])->assertOk();
    $recaudo->anular($c->id, $p->id, (int) $c->dueno->getKey(), 'Era de otro');
    expect(resumenDe('2027-02')['entro'])->toEqual(300000)->and(resumenDe('2027-03')['entro'])->toEqual(-300000)
        ->and(ComplexPayment::find($p->id)->voided_at)->not->toBeNull();
});

it('el presupuesto avisa una vez al llegar al porcentaje', function () {
    $c = conCuentas();
    $aseo = categoria('Aseo');
    $this->putJson('/v1/conjunto/contabilidad/presupuesto', ['year' => 2027, 'items' => [['category_id' => $aseo, 'amount' => 1000000]]])->assertOk();
    $enviar = function () {
        Queue::fake();
        app(AlertasDelConjunto::class)->enviar();

        return Queue::pushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'presupuesto_casi_agotado')->map(fn ($j) => [$j->vecinos, $j->mensaje])->all();
    };
    movimiento('Aseo', 899999, '2027-02-10');
    expect($enviar())->toBe([]);
    movimiento('Aseo', 1, '2027-03-10');
    expect($enviar())->toBe([[[(int) $c->dueno->getKey()], 'Ya se usó el 90 % de lo presupuestado para Aseo este año.']])
        ->and($enviar())->toBe([]);
    $this->getJson('/v1/conjunto/contabilidad/presupuesto/2027')->assertJsonFragment(['id' => $aseo, 'name' => 'Aseo', 'presupuesto' => 1000000, 'gastado' => 900000]);
    $this->putJson('/v1/conjunto/configuracion/alertas/presupuesto', ['is_on' => true, 'numbers' => [100, 80], 'sends_at' => '09:00'])->assertOk();
    $this->putJson('/v1/conjunto/configuracion/alertas/presupuesto', ['is_on' => true, 'numbers' => [101], 'sends_at' => '09:00'])->assertStatus(422);
});

it('las categorías son del conjunto: se agregan, se apagan y no se repiten ni se mezclan', function () {
    $c = conCuentas();
    $this->postJson('/v1/conjunto/contabilidad/categorias', ['kind' => 'gasto', 'name' => 'ASEO'])->assertStatus(409);
    $this->postJson('/v1/conjunto/contabilidad/categorias', ['kind' => 'gasto', 'name' => 'Piscina'])->assertCreated();
    movimiento('Piscina', 5000, '2027-03-01')->assertCreated();
    $id = (int) DB::table('complex_ledger_entries')->max('id');
    $piscina = categoria('Piscina');
    $this->putJson("/v1/conjunto/contabilidad/categorias/{$piscina}", ['name' => 'Piscina', 'is_active' => false])->assertOk();
    movimiento('Piscina', 5000, '2027-03-01')->assertStatus(409);
    movimiento('Intereses', 5000, '2027-03-01', 'gasto')->assertStatus(409);
    // Lo ya anotado sigue sumando y se puede corregir sin cambiarle la categoría.
    $this->putJson("/v1/conjunto/contabilidad/{$id}", ['category_id' => $piscina, 'happened_on' => '2027-03-01', 'description' => 'Cloro', 'amount' => 6000])->assertOk();
    expect(resumenDe('2027-03')['salio'])->toEqual(6000);

    $otro = conCuentas();
    $this->getJson("/v1/conjunto/contabilidad/{$id}")->assertNotFound();
    $this->postJson("/v1/conjunto/contabilidad/{$id}/anular", ['motivo' => 'No es mío'])->assertNotFound();
    $this->putJson("/v1/conjunto/contabilidad/categorias/{$piscina}", ['name' => 'X', 'is_active' => true])->assertNotFound();
    $this->post('/v1/conjunto/contabilidad', ['kind' => 'gasto', 'category_id' => $piscina, 'happened_on' => '2027-03-01', 'description' => 'x', 'amount' => 5], ['Accept' => 'application/json'])->assertStatus(409);
    Sanctum::actingAs($c->celador);
    foreach (['', "/{$id}", '/presupuesto/2027', '/informe?mes=2027-03'] as $r) {
        $this->getJson("/v1/conjunto/contabilidad{$r}")->assertForbidden();
    }
});

it('el vecino ve solo meses cerrados, por categoría, y si la administración lo comparte', function () {
    $c = conCuentas();
    movimiento('Aseo', 200000, '2027-02-10', mas: ['supplier' => 'Limpieza S.A.S.']);
    movimiento('Aseo', 90000, '2027-03-02');
    $this->postJson('/v1/conjunto/contabilidad/cierres', ['mes' => '2027-02'])->assertOk();
    Sanctum::actingAs($vecino = $c->vecino('1', '101'));
    $this->getJson('/v1/mi-conjunto/cuentas')->assertOk()->assertJsonPath('data', ['la_comparten' => false, 'meses' => []]);
    Sanctum::actingAs($c->dueno);
    $this->putJson('/v1/conjunto/contabilidad/ajustes', ['los_vecinos_lo_ven' => true])->assertOk();
    Sanctum::actingAs($vecino);
    $r = $this->getJson('/v1/mi-conjunto/cuentas')->assertJsonCount(1, 'data.meses')->assertJsonPath('data.meses.0.mes', '2027-02')->assertJsonPath('data.meses.0.salio', 200000);
    expect($r->getContent())->not->toContain('Limpieza');
    app(ModulosDelConjunto::class)->cambiar($c->id, 'contabilidad', false, (int) $c->dueno->getKey());
    $this->getJson('/v1/mi-conjunto/cuentas')->assertStatus(403)->assertJsonPath('message', ModulosDelConjunto::NO_HABILITADO);
});

it('el soporte se borra al año y el gasto se queda', function () {
    $c = conCuentas();
    movimiento('Aseo', 200000, '2025-01-10', mas: ['supports' => [UploadedFile::fake()->create('factura.pdf', 50, 'application/pdf')]])->assertCreated();
    $id = (int) DB::table('complex_ledger_entries')->max('id');
    // Es de hace dos años, pero se anotó hoy: dura un año desde hoy.
    app(FotosDeCasos::class)->podar();
    $this->getJson("/v1/conjunto/contabilidad/{$id}")->assertJsonCount(1, 'data.soportes')->assertJsonPath('data.files_until', '2028-03-10');
    Carbon::setTestNow('2028-03-12 10:00:00');
    app(FotosDeCasos::class)->podar();
    Sanctum::actingAs($c->dueno);
    $this->getJson("/v1/conjunto/contabilidad/{$id}")->assertJsonCount(0, 'data.soportes')->assertJsonPath('data.amount', 200000);
});
