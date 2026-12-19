<?php

declare(strict_types=1);

namespace App\Services\Identidad;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

// El correo prueba que la cuenta es suya y la clave, que el teléfono es el del registro.
class EsperaDeVerificacion
{
    // Lo que dura la espera: quien verifica al día siguiente entra con su contraseña, como siempre.
    public const HORAS = 24;

    public function abrir(User $user): string
    {
        $clave = Str::random(48);
        Cache::put($this->llave($clave), (int) $user->getKey(), now()->addHours(self::HORAS));

        return $clave;
    }

    /** null: no existe o ya se usó; false: aún sin verificar; User: verificado, y la clave se gasta. */
    public function canjear(string $clave): User|false|null
    {
        $id = Cache::get($this->llave($clave));
        $user = $id === null ? null : User::find((int) $id);

        if ($user === null) {
            return null;
        }

        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        // `pull` y no `get`: dos consultas a la vez no pueden sacar dos sesiones de la misma clave.
        return Cache::pull($this->llave($clave)) === null ? null : $user;
    }

    private function llave(string $clave): string
    {
        return 'verificacion:espera:'.hash('sha256', $clave);
    }
}
