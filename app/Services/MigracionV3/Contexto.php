<?php

declare(strict_types=1);

namespace App\Services\MigracionV3;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** Lo que comparten los pasos: el origen, la conexión del dueño del esquema y la hora de corte. */
final class Contexto
{
    private const LOTE = 500;

    /** @var array<string, array<int|string, array<string, mixed>>> */
    private array $indices = [];

    /** @var array<string, array<string, string>> */
    private array $tipos = [];

    public string $paso = '';

    public function __construct(
        public readonly Fuente $origen,
        public readonly string $conexion,
        public readonly CarbonImmutable $ahora,
        public readonly string $zonaDelOrigen = Transformaciones::ZONA_DEL_ORIGEN,
    ) {}

    public function db(): Connection
    {
        return DB::connection($this->conexion);
    }

    /** @return list<array<string, mixed>> */
    public function filas(string $tabla): array
    {
        return $this->origen->filas($tabla);
    }

    /** @return array<int|string, array<string, mixed>> */
    public function porClave(string $tabla, string $clave): array
    {
        $llave = $tabla.'|'.$clave;

        if (! isset($this->indices[$llave])) {
            $this->indices[$llave] = [];
            foreach ($this->filas($tabla) as $f) {
                $this->indices[$llave][$f[$clave]] = $f;
            }
        }

        return $this->indices[$llave];
    }

    // La hora del corte con su desfase: la sesión del migrador está en UTC.
    public function momento(): string
    {
        return $this->ahora->utc()->format('Y-m-d H:i:sP');
    }

    public function fecha(mixed $valor): ?string
    {
        return Transformaciones::fecha($valor, $this->zonaDelOrigen);
    }

    /** @param list<array<string, mixed>> $filas */
    public function insertar(string $tabla, array $filas): int
    {
        foreach (array_chunk($filas, self::LOTE) as $lote) {
            $this->db()->table($tabla)->insert($lote);
        }

        return count($filas);
    }

    // UPDATE por lotes con VALUES: los triggers corren fila por fila igual que en la app.
    /** @param list<array<string, mixed>> $filas */
    public function actualizar(string $tabla, array $filas, string $clave = 'id'): int
    {
        if ($filas === []) {
            return 0;
        }

        $tipos = $this->tiposDe($tabla);
        $columnas = array_keys($filas[0]);
        $sets = implode(', ', array_map(
            fn ($c) => "{$c} = v.{$c}::{$tipos[$c]}",
            array_values(array_filter($columnas, fn ($c) => $c !== $clave)),
        ));
        $n = 0;

        foreach (array_chunk($filas, self::LOTE) as $lote) {
            $marcas = implode(', ', array_fill(0, count($lote), '('.implode(', ', array_fill(0, count($columnas), '?')).')'));
            $valores = [];
            foreach ($lote as $f) {
                foreach ($columnas as $c) {
                    $valores[] = is_bool($f[$c]) ? ($f[$c] ? 'true' : 'false') : $f[$c];
                }
            }
            $n += $this->db()->update(
                "UPDATE app.{$tabla} t SET {$sets} FROM (VALUES {$marcas}) AS v(".implode(', ', $columnas).')'
                ." WHERE t.{$clave} = v.{$clave}::{$tipos[$clave]}",
                $valores,
            );
        }

        return $n;
    }

    // Nunca baja la secuencia: un id generado no puede chocar con uno conservado del origen.
    public function reservarHasta(string $tabla, int $tope): void
    {
        $esquema = $tabla === 'audits' ? 'audit' : 'app';
        $this->db()->select(
            "SELECT setval(pg_get_serial_sequence('{$esquema}.{$tabla}', 'id'),"
            ." greatest(?, (SELECT coalesce(max(id), 0) FROM {$esquema}.{$tabla}), 1))",
            [$tope],
        );
    }

    // Al terminar: la siguiente fila que escriba la app toma el id que sigue al mayor cargado.
    public function alinear(string $esquema, string $tabla): void
    {
        $this->db()->select(
            "SELECT setval(pg_get_serial_sequence('{$esquema}.{$tabla}', 'id'), x.m)"
            ." FROM (SELECT max(id) AS m FROM {$esquema}.{$tabla}) x WHERE x.m IS NOT NULL",
        );
    }

    public function hallazgo(string $entidad, int|string|null $origenId, string $tipo, string $decision): void
    {
        $this->db()->table('migracion.findings')->insert([
            'step' => $this->paso,
            'entity' => $entidad,
            'source_id' => $origenId === null ? null : (int) $origenId,
            'kind' => $tipo,
            'decision' => $decision,
        ]);
    }

    /** @param array<int, int> $pares origen => destino */
    public function mapear(string $entidad, string $tablaDeOrigen, array $pares): void
    {
        $filas = [];
        foreach ($pares as $origen => $destino) {
            $filas[] = ['entity' => $entidad, 'source_table' => $tablaDeOrigen, 'source_id' => $origen, 'target_id' => $destino];
        }

        foreach (array_chunk($filas, self::LOTE) as $lote) {
            $this->db()->table('migracion.id_map')->insertOrIgnore($lote);
        }
    }

    /** @return array<string, string> */
    private function tiposDe(string $tabla): array
    {
        return $this->tipos[$tabla] ??= collect($this->db()->select(
            'SELECT attname, format_type(atttypid, atttypmod) AS tipo FROM pg_attribute'
            .' WHERE attrelid = ?::regclass AND attnum > 0 AND NOT attisdropped',
            ["app.{$tabla}"],
        ))->mapWithKeys(fn ($f) => [$f->attname => $f->tipo])->all();
    }
}
