<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\EsperarVerificacionRequest;
use App\Http\Resources\Usuario\UsuarioResource;
use App\Services\Identidad\EsperaDeVerificacion;
use Illuminate\Http\JsonResponse;

// «Revisa tu correo» pregunta cada pocos segundos; al verificar, la app entra sin la contraseña.
class EsperaDeVerificacionController extends Controller
{
    public function __invoke(EsperarVerificacionRequest $request, EsperaDeVerificacion $espera): JsonResponse
    {
        $user = $espera->canjear((string) $request->validated('espera'));

        if ($user === null) {
            return response()->json([
                'verificado' => false,
                'message' => 'Esta espera ya no sirve: entra con tu correo y contraseña.',
                'reason' => 'espera_caducada',
            ], 410);
        }

        if ($user === false) {
            return response()->json(['verificado' => false]);
        }

        if (! $user->state) {
            return response()->json([
                'message' => 'Tu cuenta está deshabilitada. Comunícate con el administrador.',
                'reason' => 'account_disabled',
            ], 403);
        }

        $token = $user->createToken('auth_token')->plainTextToken;
        $user->tokens()->latest('id')->limit(1)->update([
            'ip' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 255),
        ]);

        AuthController::conSusRelaciones($user);

        return response()->json([
            'verificado' => true,
            'user' => new UsuarioResource($user),
            'token' => $token,
        ]);
    }
}
