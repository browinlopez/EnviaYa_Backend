<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;
use OwenIt\Auditing\Models\Audit;

/**
 * Deja una fila en Auditoría para un cambio que no pasa por un modelo auditable:
 * repartir áreas y permisos, quitar el segundo factor o pedir un enlace de clave.
 *
 * Escribe en la misma tabla que el paquete, así la pantalla de Auditoría lo muestra
 * con el resto y lo filtra por tipo y registro sin otra consulta.
 */
final class RastroEnAuditoria
{
    /**
     * @param  array<string, mixed>  $antes
     * @param  array<string, mixed>  $despues
     */
    public static function anotar(string $tipo, int $id, string $evento, array $antes, array $despues): void
    {
        $quien = auth()->user();
        $peticion = request();

        Audit::query()->create([
            'user_type' => $quien?->getMorphClass(),
            'user_id' => $quien?->getAuthIdentifier(),
            'event' => $evento,
            'auditable_type' => $tipo,
            'auditable_id' => $id,
            'old_values' => $antes,
            'new_values' => $despues,
            'url' => $peticion->fullUrl(),
            'ip_address' => $peticion->ip(),
            'user_agent' => Str::limit((string) $peticion->userAgent(), 1000, ''),
        ]);
    }
}
