<?php

declare(strict_types=1);

namespace App\Queries;

use Illuminate\Support\Facades\DB;

// La historia de un registro desde la vista sin secretos, para quien lo atiende sin ver Auditoría.
final class HistorialDelRegistro
{
    private const VISTA = 'audit.audits_panel';

    /** Campos que guardan una persona: se muestran con su nombre y no con el número. */
    private const PERSONAS = ['assigned_to', 'user_id'];

    /** Tope de filas: la ficha muestra la historia reciente, la completa está en Auditoría. */
    private const TOPE = 200;

    public static function sePuedeLeer(): bool
    {
        return (bool) DB::selectOne(
            "SELECT coalesce(has_table_privilege(to_regclass(?), 'SELECT'), false) AS puede",
            [self::VISTA],
        )->puede;
    }

    /** @return list<array<string, mixed>> */
    public static function de(string $tipo, int $id): array
    {
        $filas = DB::table(self::VISTA.' as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.auditable_type', $tipo)
            ->where('a.auditable_id', $id)
            ->orderByDesc('a.id')
            ->limit(self::TOPE)
            ->get(['a.id', 'a.event', 'a.old_values', 'a.new_values', 'a.created_at', 'u.name as user_name']);

        $decodificadas = $filas->map(fn ($f) => [
            'fila' => $f,
            'antes' => json_decode((string) ($f->old_values ?? '{}'), true) ?: [],
            'despues' => json_decode((string) ($f->new_values ?? '{}'), true) ?: [],
        ]);

        $nombres = self::nombresDe($decodificadas->all());

        return $decodificadas->map(function (array $d) use ($nombres) {
            $campos = array_unique(array_merge(array_keys($d['antes']), array_keys($d['despues'])));

            return [
                'id' => (int) $d['fila']->id,
                'event' => $d['fila']->event,
                'created_at' => $d['fila']->created_at,
                'user_name' => $d['fila']->user_name,
                'cambios' => array_values(array_map(fn ($campo) => [
                    'campo' => $campo,
                    'antes' => self::legible($campo, $d['antes'][$campo] ?? null, $nombres),
                    'despues' => self::legible($campo, $d['despues'][$campo] ?? null, $nombres),
                ], $campos)),
            ];
        })->values()->all();
    }

    // Auditoría muestra «Responsable: Ana» y no un número: cambia ids de persona por su nombre.
    /**
     * @param  iterable<object>  $filas  con `old_values` y `new_values` en texto JSON
     */
    public static function nombrarPersonas(iterable $filas): void
    {
        $decodificadas = [];
        foreach ($filas as $f) {
            $decodificadas[] = ['fila' => $f,
                'antes' => json_decode((string) ($f->old_values ?? '{}'), true) ?: [],
                'despues' => json_decode((string) ($f->new_values ?? '{}'), true) ?: []];
        }

        $nombres = self::nombresDe($decodificadas);

        foreach ($decodificadas as $d) {
            foreach (['antes' => 'old_values', 'despues' => 'new_values'] as $lado => $columna) {
                $valores = $d[$lado];
                $cambio = false;
                foreach ($valores as $campo => $v) {
                    if (self::esPersona((string) $campo) && is_numeric($v)) {
                        $valores[$campo] = self::legible((string) $campo, $v, $nombres);
                        $cambio = true;
                    }
                }
                if ($cambio) {
                    $d['fila']->{$columna} = json_encode($valores, JSON_UNESCAPED_UNICODE);
                }
            }
        }
    }

    /**
     * @param  list<array{antes: array<string, mixed>, despues: array<string, mixed>}>  $filas
     * @return array<int, string>
     */
    private static function nombresDe(array $filas): array
    {
        $ids = [];

        foreach ($filas as $d) {
            foreach ([$d['antes'], $d['despues']] as $valores) {
                foreach ($valores as $campo => $v) {
                    if (self::esPersona((string) $campo) && is_numeric($v)) {
                        $ids[] = (int) $v;
                    }
                }
            }
        }

        if ($ids === []) {
            return [];
        }

        return DB::table('users')->whereIn('id', array_unique($ids))->pluck('name', 'id')
            ->map(fn ($n) => (string) $n)->all();
    }

    /** @param  array<int, string>  $nombres */
    private static function legible(string $campo, mixed $valor, array $nombres): mixed
    {
        if (self::esPersona($campo) && is_numeric($valor)) {
            return $nombres[(int) $valor] ?? '#'.$valor;
        }

        return $valor;
    }

    // `updated_by`, `reviewed_by`, `counted_by`…: todo «_by» guarda quién lo hizo.
    private static function esPersona(string $campo): bool
    {
        return in_array($campo, self::PERSONAS, true) || str_ends_with($campo, '_by');
    }
}
