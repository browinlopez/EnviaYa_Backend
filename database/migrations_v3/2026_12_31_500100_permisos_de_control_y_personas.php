<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Lo que decidió el dueño tras la auditoría de control y personas; suma filas o las apaga, nunca borra.
return new class extends Migration
{
    /** Área => [módulo => gestiona]; conceder nunca baja un `gestionar` que ya estaba. */
    private const CONCEDER = [
        'calidad' => ['usuarios' => false, 'usuarios.bloqueo' => true],
        'operaciones' => ['usuarios' => false, 'usuarios.bloqueo' => true],
        'gerencia' => ['reportes.metas' => true],
        'marketing' => ['comercial.inactivos' => true, 'comercial.referidos' => false],
        'comercial' => ['marketing.cupones' => true],
    ];

    public function up(): void
    {
        $db = DB::connection($this->getConnection());

        foreach (self::CONCEDER as $area => $permisos) {
            $id = $db->table('areas')->where('code', $area)->value('id');

            if ($id === null) {
                continue; // un área de fábrica que Tecnología retiró no se revive
            }

            foreach ($permisos as $modulo => $gestiona) {
                $fila = $db->table('area_modules')->where('area_id', $id)->where('module', $modulo)->first();

                if ($fila === null) {
                    $db->table('area_modules')->insert([
                        'area_id' => $id, 'module' => $modulo, 'can_view' => true, 'can_manage' => $gestiona,
                    ]);

                    continue;
                }

                $db->table('area_modules')->where('area_id', $id)->where('module', $modulo)
                    ->update(['can_view' => true, 'can_manage' => $gestiona || (bool) $fila->can_manage]);
            }
        }
    }

    public function down(): void
    {
        $db = DB::connection($this->getConnection());

        foreach (self::CONCEDER as $area => $permisos) {
            $id = $db->table('areas')->where('code', $area)->value('id');

            if ($id !== null) {
                $db->table('area_modules')->where('area_id', $id)->whereIn('module', array_keys($permisos))
                    ->update(['can_view' => false, 'can_manage' => false]);
            }
        }
    }
};
