<?php

declare(strict_types=1);

namespace Tests\V3\Negocios;

use App\Models\Business;
use App\Models\User;
use App\Models\User\UserAddress;
use App\Services\Negocios\DuenosDelNegocio;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\V3\Identidad\Personas;

// Tiendas V3 armadas por el modelo, como el panel y la app; todo se deshace con la transacción.
final class Tiendas
{
    public const LAT = 4.6097100;

    public const LNG = -74.0817500;

    /** @param array<string, mixed> $datos */
    public static function crear(array $datos = []): Business
    {
        return Business::create($datos + [
            'name' => 'Tienda V3 '.Str::random(6),
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'type' => 1,
            'state' => true,
            'accepting_orders' => true,
        ])->fresh();
    }

    public static function cuenta(string $nombre = 'Dueña Prueba'): User
    {
        return User::create([
            'name' => $nombre,
            'email' => 'v3-'.Str::lower(Str::random(10)).'@vecipaya.test',
            'password' => Hash::make(Personas::CLAVE),
            'state' => true,
            'email_verified_at' => now(),
        ]);
    }

    // Afiliarse pide una dirección guardada (regla del 2026-12-04); sin coordenadas todas llegan.
    public static function direccion(User $persona, ?float $lat = null, ?float $lng = null): int
    {
        return (int) UserAddress::create([
            'user_id' => $persona->getKey(), 'address' => 'Calle 1 # 2-3', 'state' => 1,
            'latitude' => $lat, 'longitude' => $lng,
        ])->getKey();
    }

    /** @return array{0: User, 1: Business} */
    public static function conDueno(array $datos = []): array
    {
        $negocio = self::crear($datos);
        $dueno = self::cuenta();
        app(DuenosDelNegocio::class)->vincular((int) $dueno->getKey(), (int) $negocio->getKey());

        return [$dueno->fresh(), $negocio];
    }

    /** @return array<string, string> ruta => tipo, como `formaDe()` de las pruebas de contrato */
    public static function forma(mixed $valor, string $camino = ''): array
    {
        if (is_array($valor) && $valor !== [] && array_is_list($valor)) {
            return self::forma($valor[0], $camino.'[]');
        }

        if (is_array($valor) && ! array_is_list($valor)) {
            $fuera = [];
            foreach ($valor as $clave => $dentro) {
                $fuera += self::forma($dentro, $camino === '' ? (string) $clave : $camino.'.'.$clave);
            }
            ksort($fuera);

            return $fuera;
        }

        return [$camino => get_debug_type($valor)];
    }

    /** @return array<string, string> la forma congelada de una respuesta en tests/V3/Contrato */
    public static function congelada(string $clave): array
    {
        $todo = json_decode((string) file_get_contents(
            base_path('tests/V3/Contrato/forma-de-las-respuestas.json'),
        ), true);

        return $todo[$clave]['forma'];
    }
}
