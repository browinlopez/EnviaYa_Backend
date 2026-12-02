<?php

declare(strict_types=1);

namespace App\Services\Identidad;

use App\Models\User;
use Illuminate\Support\Carbon;

/** El token del correo de verificación: en la base solo queda su huella SHA-256 (ADR-002). */
class EnlaceDeVerificacion
{
    public const MINUTOS = 60;

    /** Devuelve el token del enlace; si el vigente sirve, es el mismo que ya se envió. */
    public function emitir(User $user): string
    {
        $vence = $user->email_verification_expires_at;

        if (! $vence instanceof Carbon || $vence->isPast() || $user->email_verification_token_hash === null) {
            $vence = now()->addMinutes(self::MINUTOS);
            $user->forceFill([
                'email_verification_expires_at' => $vence,
                'email_verification_token_hash' => hash('sha256', $this->token($user, $vence)),
            ])->save();
        }

        $token = $this->token($user, $vence);

        // Un enlace vigente se reutiliza: el primer correo que la persona abra le tiene que servir.
        return hash_equals((string) $user->email_verification_token_hash, hash('sha256', $token))
            ? $token
            : $this->renovar($user);
    }

    public function buscar(string $token): ?User
    {
        return $token === '' ? null : User::where('email_verification_token_hash', hash('sha256', $token))->first();
    }

    private function renovar(User $user): string
    {
        $user->forceFill(['email_verification_expires_at' => null])->save();

        return $this->emitir($user);
    }

    // Derivado de la clave de la app: se puede volver a calcular sin guardarlo en claro.
    private function token(User $user, Carbon $vence): string
    {
        return hash_hmac('sha256', 'verificacion|'.$user->getKey().'|'.$vence->getTimestamp(), (string) config('app.key'));
    }
}
