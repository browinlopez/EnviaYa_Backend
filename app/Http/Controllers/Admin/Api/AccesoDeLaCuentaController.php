<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\QuitarSegundoFactorRequest;
use App\Models\User;
use App\Support\RastroEnAuditoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Throwable;

/**
 * AYUDAR A ENTRAR A QUIEN NO PUEDE
 *
 * Tecnología no ve ni pone contraseñas: manda el mismo enlace de recuperación que
 * pide la persona desde la app. Y si alguien perdió el teléfono del segundo
 * factor, se le quita para que lo vuelva a activar; todo queda en Auditoría.
 */
class AccesoDeLaCuentaController extends Controller
{
    public function enlaceDeClave(int $id): JsonResponse
    {
        $usuario = User::findOr($id, fn () => abort(404, 'El usuario no existe.'));

        if (! $usuario->email) {
            return response()->json(['message' => 'Esta cuenta no tiene correo: no hay a dónde mandar el enlace.'], 422);
        }

        try {
            $estado = Password::sendResetLink(['email' => $usuario->email]);
        } catch (Throwable $e) {
            Log::error('No se pudo enviar el enlace de clave desde el panel', ['error' => $e->getMessage()]);

            return response()->json(['message' => 'No pudimos enviar el correo. Intenta de nuevo en un momento.'], 500);
        }

        if ($estado === Password::RESET_THROTTLED) {
            return response()->json(['message' => 'Ya se le mandó un enlace hace muy poco. Espera un minuto.'], 429);
        }

        if ($estado !== Password::RESET_LINK_SENT) {
            return response()->json(['message' => 'No se pudo mandar el enlace a esta cuenta.'], 422);
        }

        RastroEnAuditoria::anotar(User::class, $id, 'enlace_de_clave', [], ['correo' => $usuario->email]);

        return response()->json(['message' => "Le mandamos a {$usuario->email} un enlace para poner una contraseña nueva."]);
    }

    public function quitarSegundoFactor(QuitarSegundoFactorRequest $request, int $id): JsonResponse
    {
        $usuario = User::findOr($id, fn () => abort(404, 'El usuario no existe.'));

        if ((int) $request->user()?->getKey() === $id) {
            return response()->json(['message' => 'El tuyo se quita en Mi cuenta, con tu contraseña.'], 422);
        }

        if (! $usuario->tieneSegundoFactor()) {
            return response()->json(['message' => 'Esta persona no tiene el segundo factor activo.'], 422);
        }

        DB::transaction(function () use ($id, $request) {
            // Por DB::table: el secreto y los códigos no tienen por qué pasar por la tabla de auditoría.
            DB::table('users')->where('id', $id)->update([
                'two_factor_secret' => null, 'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null, 'updated_at' => now(),
            ]);

            // Si el teléfono se perdió, alguien más pudo tener la sesión: se cierran todas.
            DB::table('personal_access_tokens')->where('tokenable_type', User::class)
                ->where('tokenable_id', $id)->delete();

            RastroEnAuditoria::anotar(User::class, $id, 'segundo_factor_quitado', ['segundo_factor' => 'activo'],
                ['segundo_factor' => 'quitado', 'motivo' => (string) $request->string('motivo')]);
        });

        return response()->json(['message' => 'Segundo factor quitado. La persona puede volver a activarlo en Mi cuenta.']);
    }

    /** Los teléfonos que reciben push de esta cuenta y con qué versión: responde «no me llegan». */
    public function aparatos(int $id): JsonResponse
    {
        abort_unless(DB::table('users')->where('id', $id)->exists(), 404, 'El usuario no existe.');

        return response()->json(['data' => DB::table('device_tokens')->where('user_id', $id)
            ->orderByDesc('last_seen_at')->limit(20)
            ->get(['id', 'platform', 'app_version', 'device_name', 'last_seen_at', 'failed_at', 'fail_reason', 'created_at'])]);
    }
}
