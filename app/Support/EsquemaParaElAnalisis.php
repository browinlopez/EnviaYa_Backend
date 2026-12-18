<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Concerns\NombresDeAntes;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use ReflectionClass;
use Symfony\Component\Finder\Finder;

// Las columnas de la V3 como migración, para que Larastan deduzca las propiedades de los modelos.
final class EsquemaParaElAnalisis
{
    public const ARCHIVO = 'database/esquema_para_analisis/esquema_v3.php';

    private const TIPOS = [
        'bigint' => 'bigInteger',
        'integer' => 'integer',
        'smallint' => 'smallInteger',
        'numeric' => 'decimal',
        'real' => 'double',
        'double precision' => 'double',
        'boolean' => 'boolean',
        'uuid' => 'uuid',
        'json' => 'json',
        'jsonb' => 'json',
        'date' => 'date',
        'timestamp with time zone' => 'timestamp',
        'timestamp without time zone' => 'timestamp',
        'time without time zone' => 'time',
        'time with time zone' => 'time',
        'bytea' => 'binary',
    ];

    // Lo que un alias de `NombresDeAntes` dice que devuelve, en el mismo vocabulario.
    private const TIPOS_DE_ALIAS = ['int' => 'integer', 'bool' => 'boolean', 'boolean' => 'boolean'];

    public static function generar(Connection $base): string
    {
        $tablas = [];
        foreach ($base->select(
            "select table_name, column_name, data_type, is_nullable
             from information_schema.columns where table_schema = 'app'
             order by table_name, ordinal_position"
        ) as $c) {
            $tablas[$c->table_name][$c->column_name] = [self::TIPOS[$c->data_type] ?? 'string', $c->is_nullable === 'YES'];
        }

        foreach (self::aliasPorTabla() as $tabla => $alias) {
            foreach ($alias as $nombre => [$destino, $tipo]) {
                $real = $tablas[$tabla][$destino] ?? null;
                if ($real === null || isset($tablas[$tabla][$nombre])) {
                    continue;
                }
                $tablas[$tabla][$nombre] = [self::TIPOS_DE_ALIAS[$tipo] ?? $real[0], $real[1]];
            }
        }

        ksort($tablas);
        $cuerpo = '';
        foreach ($tablas as $tabla => $columnas) {
            $cuerpo .= "        Schema::create('{$tabla}', function (Blueprint \$table) {\n";
            foreach ($columnas as $nombre => [$metodo, $nulo]) {
                $cuerpo .= "            \$table->{$metodo}('{$nombre}')".($nulo ? '->nullable()' : '').";\n";
            }
            $cuerpo .= "        });\n\n";
        }

        return "<?php\n\n"
            ."// Generado por scripts/esquema_para_larastan.php para Larastan; no se edita ni se corre.\n\n"
            ."use Illuminate\\Database\\Migrations\\Migration;\n"
            ."use Illuminate\\Database\\Schema\\Blueprint;\n"
            ."use Illuminate\\Support\\Facades\\Schema;\n\n"
            ."return new class extends Migration\n{\n    public function up(): void\n    {\n"
            .rtrim($cuerpo)."\n    }\n};\n";
    }

    /** @return array<string, array<string, array{0: string, 1: ?string}>> */
    private static function aliasPorTabla(): array
    {
        $salida = [];
        foreach ((new Finder)->files()->in(app_path('Models'))->name('*.php')->sortByName() as $archivo) {
            $clase = 'App\\Models\\'.str_replace(['/', '.php'], ['\\', ''], $archivo->getRelativePathname());
            if (! class_exists($clase) || ! in_array(NombresDeAntes::class, class_uses_recursive($clase), true)) {
                continue;
            }
            $reflejo = new ReflectionClass($clase);
            if ($reflejo->isAbstract() || ! $reflejo->isSubclassOf(Model::class) || ! $reflejo->hasProperty('nombresDeAntes')) {
                continue;
            }
            /** @var Model $modelo */
            $modelo = $reflejo->newInstanceWithoutConstructor();
            $tabla = $modelo->getTable();
            $salida[$tabla] = ($salida[$tabla] ?? []) + (array) $reflejo->getProperty('nombresDeAntes')->getDefaultValue();
        }

        return $salida;
    }
}
