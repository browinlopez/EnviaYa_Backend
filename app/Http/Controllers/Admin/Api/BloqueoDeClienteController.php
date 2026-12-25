<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BloquearClienteRequest;
use App\Models\User;
use App\Services\Identidad\RolesDelUsuario;
use App\Support\RastroEnAuditoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Calidad y Operaciones bloquean a un cliente abusivo sin poder editar cuentas.
 *
 * Solo compradores: al personal y a los domiciliarios los manejan sus propias
 * pantallas. Bloquear apaga la cuenta y cierra sus sesiones; nunca borra nada.
 */
class BloqueoDeClienteController extends Controller
{
    public function __invoke(BloquearClienteRequest $request, int $id): JsonResponse
    {
        $cliente = DB::table('users as u')->where('u.id', $id)
            ->first(['u.id', 'u.status', DB::raw(RolesDelUsuario::sqlDelRol('u.id').' as rol')]);

        abort_if($cliente === null, 404, 'El usuario no existe.');

        if ((int) $cliente->rol !== 1) {
            return response()->json(['message' => 'Desde aquí solo se bloquea a clientes.'], 422);
        }

        $bloquear = $request->boolean('bloquear');
        $estaba = (int) $cliente->status === 1 ? 'activa' : 'bloqueada';

        if (($estaba === 'bloqueada') === $bloquear) {
            return response()->json([
                'message' => $bloquear ? 'La cuenta ya estaba bloqueada.' : 'La cuenta ya estaba activa.',
            ], 422);
        }

        DB::transaction(function () use ($id, $bloquear, $estaba, $request) {
            DB::table('users')->where('id', $id)->update(['status' => $bloquear ? 0 : 1, 'updated_at' => now()]);

            // Apagar la cuenta no corta la sesión que ya tenía abierta: se cierran aquí.
            if ($bloquear) {
                DB::table('personal_access_tokens')->where('tokenable_type', User::class)
                    ->where('tokenable_id', $id)->delete();
            }

            RastroEnAuditoria::anotar(User::class, $id, $bloquear ? 'cuenta_bloqueada' : 'cuenta_desbloqueada',
                ['estado' => $estaba],
                ['estado' => $bloquear ? 'bloqueada' : 'activa', 'motivo' => (string) $request->string('motivo')]);
        });

        return response()->json([
            'message' => $bloquear ? 'Cuenta bloqueada.' : 'Cuenta desbloqueada.',
            'state' => ! $bloquear,
        ]);
    }
}
