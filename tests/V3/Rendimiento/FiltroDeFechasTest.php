<?php

declare(strict_types=1);

use App\Support\FiltroDeFechas;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

// El rol de la app no crea tablas, ni temporales: las fechas viajan como una lista VALUES.
function conFechas(array $momentos): Expression
{
    $filas = collect($momentos)
        ->map(fn ($m) => "('".CarbonImmutable::parse($m)->format('Y-m-d H:i:s')."'::timestamp(0))")
        ->implode(', ');

    return DB::raw("(values {$filas}) as filtro_de_fechas_prueba(cuando)");
}

it('un dia va de su medianoche a la siguiente, sin incluirla', function () {
    $hoy = CarbonImmutable::today();

    $t = conFechas([
        $hoy->subSecond(),
        $hoy,
        $hoy->addHours(13),
        $hoy->addHours(23)->addMinutes(59)->addSeconds(59),
        $hoy->addDay(),
    ]);

    $n = FiltroDeFechas::unDia(DB::table($t), 'cuando', $hoy)->count();

    expect($n)->toBe(3);

    $comoAntes = DB::table($t)->whereDate('cuando', $hoy->toDateString())->count();
    expect($n)->toBe($comoAntes);
});

it('HASTA incluye el dia entero, que es donde se pierde un dia sin avisar', function () {
    $dia = CarbonImmutable::parse('2026-11-05');

    $t = conFechas([
        $dia->subDay()->addHours(10),
        $dia,
        $dia->addHours(15),
        $dia->addHours(23)->addMinutes(59)->addSeconds(59),
        $dia->addDay(),
    ]);

    $n = FiltroDeFechas::hasta(DB::table($t), 'cuando', '2026-11-05')->count();

    expect($n)->toBe(4);

    expect($n)->toBe(
        DB::table($t)->whereDate('cuando', '<=', '2026-11-05')->count()
    );

    $ingenua = DB::table($t)->where('cuando', '<=', '2026-11-05')->count();
    expect($ingenua)->toBeLessThan($n);
});

it('DESDE si es la traduccion directa', function () {
    $dia = CarbonImmutable::parse('2026-11-05');

    $t = conFechas([
        $dia->subSecond(),
        $dia,
        $dia->addHours(20),
        $dia->addDay(),
    ]);

    $n = FiltroDeFechas::desde(DB::table($t), 'cuando', '2026-11-05')->count();

    expect($n)->toBe(3);
    expect($n)->toBe(
        DB::table($t)->whereDate('cuando', '>=', '2026-11-05')->count()
    );
});

it('acepta el dia como texto o como fecha, que es como llegan', function () {
    $hoy = CarbonImmutable::today();
    $t = conFechas([$hoy->addHours(10), $hoy->addDay()->addHours(10)]);

    $conTexto = FiltroDeFechas::unDia(DB::table($t), 'cuando', $hoy->toDateString())->count();
    $conCarbon = FiltroDeFechas::unDia(DB::table($t), 'cuando', $hoy)->count();
    $conNow = FiltroDeFechas::unDia(DB::table($t), 'cuando', now())->count();

    expect($conTexto)->toBe(1);
    expect($conCarbon)->toBe(1);
    expect($conNow)->toBe(1);
});

it('la hora del dia no se cuela en el filtro', function () {
    $hoy = CarbonImmutable::today();
    $t = conFechas([$hoy->addHours(2), $hoy->addHours(22)]);

    $mediaTarde = $hoy->addHours(16);

    expect(FiltroDeFechas::unDia(DB::table($t), 'cuando', $mediaTarde)->count())
        ->toBe(2);
});

it('ANTES DE no incluye el dia, que es como se pregunta si algo vencio', function () {
    $dia = CarbonImmutable::parse('2026-11-05');

    $t = conFechas([
        $dia->subDay()->addHours(10),
        $dia->subSecond(),
        $dia,
        $dia->addHours(15),
    ]);

    $n = FiltroDeFechas::antesDe(DB::table($t), 'cuando', '2026-11-05')->count();

    expect($n)->toBe(2);
    expect($n)->toBe(
        DB::table($t)->whereDate('cuando', '<', '2026-11-05')->count()
    );
});

it('EL ANIO va del 1 de enero al 1 de enero siguiente', function () {
    $t = conFechas([
        '2030-12-31 23:59:59',
        '2031-01-01 00:00:00',
        '2031-07-15 12:00:00',
        '2031-12-31 23:59:59',
        '2032-01-01 00:00:00',
    ]);

    expect(FiltroDeFechas::elAnio(DB::table($t), 'cuando', 2031)->count())->toBe(3);

    expect(FiltroDeFechas::elAnio(DB::table($t), 'cuando', 2031)->count())
        ->toBe(DB::table($t)->whereYear('cuando', 2031)->count());
});

it('EL MES exige el anio, y ahi esta la trampa que tenia el codigo viejo', function () {
    $t = conFechas([
        '2030-11-10 10:00:00',
        '2031-10-31 23:59:59',
        '2031-11-01 00:00:00',
        '2031-11-30 23:59:59',
        '2031-12-01 00:00:00',
    ]);

    expect(FiltroDeFechas::elMes(DB::table($t), 'cuando', 2031, 11)->count())->toBe(2);

    expect(FiltroDeFechas::elMes(DB::table($t), 'cuando', 2031, 11)->count())
        ->toBe(DB::table($t)->whereMonth('cuando', 11)->whereYear('cuando', 2031)->count());

    expect(DB::table($t)->whereMonth('cuando', 11)->count())->toBe(3);
});

it('diciembre no se sale del anio al sumar un mes', function () {
    $t = conFechas([
        '2031-11-30 23:59:59',
        '2031-12-01 00:00:00',
        '2031-12-31 23:59:59',
        '2032-01-01 00:00:00',
    ]);

    expect(FiltroDeFechas::elMes(DB::table($t), 'cuando', 2031, 12)->count())->toBe(2);
});

it('en app/ no queda NINGUNA de las funciones de fecha, y este guardia lo mantiene', function () {
    $prohibidas = ['whereDate(', 'whereYear(', 'whereMonth(', 'whereDay(', 'whereTime('];
    $conWhereDate = [];

    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path()));

    foreach ($it as $fichero) {
        if ($fichero->getExtension() !== 'php') {
            continue;
        }

        $codigo = '';

        foreach (token_get_all(file_get_contents($fichero->getPathname())) as $pieza) {
            if (is_array($pieza) && in_array($pieza[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $codigo .= is_array($pieza) ? $pieza[1] : $pieza;
        }

        foreach ($prohibidas as $prohibida) {
            if (str_contains($codigo, $prohibida)) {
                $conWhereDate[] = str_replace(app_path().DIRECTORY_SEPARATOR, '', $fichero->getPathname())
                    .' -> '.$prohibida;
            }
        }
    }

    expect($conWhereDate)->toBe([]);
});

it('el guardia encuentra un whereDate cuando lo hay', function () {
    $falso = sys_get_temp_dir().'/guardia_'.uniqid().'.php';
    file_put_contents($falso, "<?php\n\$q->whereDate('x', now());\n");

    $codigo = '';
    foreach (token_get_all(file_get_contents($falso)) as $pieza) {
        if (is_array($pieza) && in_array($pieza[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $codigo .= is_array($pieza) ? $pieza[1] : $pieza;
    }

    expect(str_contains($codigo, 'whereDate('))->toBeTrue();

    file_put_contents($falso, "<?php\n// esto decia \$q->whereDate('x', now());\n");

    $soloComentario = '';
    foreach (token_get_all(file_get_contents($falso)) as $pieza) {
        if (is_array($pieza) && in_array($pieza[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $soloComentario .= is_array($pieza) ? $pieza[1] : $pieza;
    }

    expect(str_contains($soloComentario, 'whereDate('))->toBeFalse();

    @unlink($falso);
});
