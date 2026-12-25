<?php

use App\Support\AreasSemilla;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Suma o quita permisos puntuales: lo que Tecnología ajustó a mano en cada área se conserva.
return new class extends Migration
{
    /** Área => [módulo => gestiona]; conceder nunca baja un `gestionar` que ya estaba. */
    private const CONCEDER = [
        'gerencia' => [
            'efectivo' => false, 'negocios.finanzas' => false, 'comercial' => false,
            'comercial.prospectos' => false, 'comercial.impulsadores' => false,
            'comercial.referidos' => false, 'comercial.pagos' => false,
        ],
        'contabilidad' => ['negocios.finanzas' => false],
        'calidad' => ['chats' => true, 'fallos' => false],
        'sst' => ['solicitudes' => true],
    ];

    /** Quitar es apagar la fila, no borrarla: el proyecto no borra registros. */
    private const QUITAR = [
        'gerencia' => ['sst.documentos'],
    ];

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $operaciones = AreasSemilla::definiciones()['operaciones'];

        $id = $db->table('areas')->where('code', 'operaciones')->value('id');

        if ($id === null) {
            $db->table('areas')->insert([
                'code' => 'operaciones', 'name' => $operaciones['name'],
                'description' => $operaciones['description'], 'is_system' => false, 'status' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $modulos = array_fill_keys($operaciones['ver'], false);
        $modulos = array_merge($modulos, array_fill_keys($operaciones['gestionar'], true));

        foreach (['operaciones' => $modulos] + self::CONCEDER as $area => $permisos) {
            foreach ($permisos as $modulo => $gestiona) {
                $this->conceder($db, $area, $modulo, $gestiona);
            }
        }

        foreach (self::QUITAR as $area => $quitados) {
            $this->apagar($db, $area, $quitados);
        }
    }

    public function down(): void
    {
        $db = DB::connection($this->getConnection());

        foreach (self::CONCEDER as $area => $permisos) {
            $this->apagar($db, $area, array_keys($permisos));
        }

        foreach (self::QUITAR as $area => $quitados) {
            foreach ($quitados as $modulo) {
                $this->conceder($db, $area, $modulo, false);
            }
        }

        // El área se desactiva y no se borra: puede tener personas asignadas.
        $db->table('areas')->where('code', 'operaciones')->update(['status' => 0, 'updated_at' => now()]);
    }

    private function conceder($db, string $area, string $modulo, bool $gestiona): void
    {
        $id = $db->table('areas')->where('code', $area)->value('id');

        if ($id === null) {
            return; // un área de fábrica que Tecnología retiró no se revive
        }

        $fila = $db->table('area_modules')->where('area_id', $id)->where('module', $modulo)->first();

        if ($fila === null) {
            $db->table('area_modules')->insert([
                'area_id' => $id, 'module' => $modulo, 'can_view' => true, 'can_manage' => $gestiona,
            ]);

            return;
        }

        $db->table('area_modules')->where('area_id', $id)->where('module', $modulo)
            ->update(['can_view' => true, 'can_manage' => $gestiona || (bool) $fila->can_manage]);
    }

    /** @param  list<string>  $modulos */
    private function apagar($db, string $area, array $modulos): void
    {
        $id = $db->table('areas')->where('code', $area)->value('id');

        if ($id !== null) {
            $db->table('area_modules')->where('area_id', $id)->whereIn('module', $modulos)
                ->update(['can_view' => false, 'can_manage' => false]);
        }
    }
};
