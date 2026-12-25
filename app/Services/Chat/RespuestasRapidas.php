<?php

declare(strict_types=1);

namespace App\Services\Chat;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

// Del negocio y no del aparato: el panel y la app ven las mismas; sin propias, las de siempre.
final class RespuestasRapidas
{
    public const MAXIMO = 30;

    /** @return array{propias: bool, data: list<array{id: int, texto: string, orden: int, activa: bool}>} */
    public function de(int $negocioId): array
    {
        $filas = DB::table('chat_quick_replies')->where('business_id', $negocioId)->whereNull('deleted_at')
            ->orderBy('position')->orderBy('id')->get(['id', 'body', 'position', 'is_active']);

        return [
            // Con alguna guardada alguna vez, la lista vacía es una decisión del tendero.
            'propias' => DB::table('chat_quick_replies')->where('business_id', $negocioId)->exists(),
            'data' => $filas->map(fn ($f) => self::comoRespuesta($f))->values()->all(),
        ];
    }

    public function cuantas(int $negocioId): int
    {
        return DB::table('chat_quick_replies')->where('business_id', $negocioId)->whereNull('deleted_at')->count();
    }

    /**
     * @param  array{texto: string, orden?: int|null, activa?: bool|null}  $datos
     * @return array{id: int, texto: string, orden: int, activa: bool}
     */
    public function crear(int $negocioId, array $datos, ?int $autor): array
    {
        $orden = $datos['orden'] ?? ((int) DB::table('chat_quick_replies')->where('business_id', $negocioId)
            ->whereNull('deleted_at')->max('position') + 1);

        $id = (int) DB::table('chat_quick_replies')->insertGetId([
            'business_id' => $negocioId,
            'body' => trim($datos['texto']),
            'position' => min(1000, (int) $orden),
            'is_active' => $datos['activa'] ?? true,
            'created_by' => $autor,
            'updated_by' => $autor,
        ]);

        return $this->una($negocioId, $id) ?? throw new LogicException('La respuesta recién creada no aparece.');
    }

    /**
     * @param  array{texto?: string, orden?: int|null, activa?: bool|null}  $datos
     * @return array{id: int, texto: string, orden: int, activa: bool}|null null si no es de este negocio
     */
    public function editar(int $negocioId, int $id, array $datos, ?int $autor): ?array
    {
        $cambios = array_filter([
            'body' => isset($datos['texto']) ? trim($datos['texto']) : null,
            'position' => isset($datos['orden']) ? (int) $datos['orden'] : null,
            'is_active' => $datos['activa'] ?? null,
        ], fn ($v) => $v !== null);

        $tocadas = $this->viva($negocioId, $id)->update($cambios + ['updated_by' => $autor, 'updated_at' => now()]);

        return $tocadas === 0 ? null : $this->una($negocioId, $id);
    }

    // Borrado suave: la fila queda para saber qué tenía la tienda; deja de salir en el chat.
    public function retirar(int $negocioId, int $id, ?int $autor): bool
    {
        return $this->viva($negocioId, $id)
            ->update(['is_active' => false, 'deleted_at' => now(), 'updated_by' => $autor, 'updated_at' => now()]) > 0;
    }

    /** @return array{id: int, texto: string, orden: int, activa: bool}|null */
    private function una(int $negocioId, int $id): ?array
    {
        $fila = $this->viva($negocioId, $id)->first(['id', 'body', 'position', 'is_active']);

        return $fila === null ? null : self::comoRespuesta($fila);
    }

    private function viva(int $negocioId, int $id): Builder
    {
        return DB::table('chat_quick_replies')->where('business_id', $negocioId)->where('id', $id)->whereNull('deleted_at');
    }

    /** @return array{id: int, texto: string, orden: int, activa: bool} */
    private static function comoRespuesta(object $f): array
    {
        return ['id' => (int) $f->id, 'texto' => (string) $f->body, 'orden' => (int) $f->position, 'activa' => (bool) $f->is_active];
    }
}
