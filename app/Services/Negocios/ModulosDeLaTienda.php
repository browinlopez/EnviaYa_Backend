<?php

declare(strict_types=1);

namespace App\Services\Negocios;

use Illuminate\Support\Facades\DB;

// Lo que VeciPa'Ya le puede apagar a una tienda puntual; los pedidos de la app nunca se apagan.
class ModulosDeLaTienda
{
    public const MODULOS = [
        'mostrador' => [
            'etiqueta' => 'Mostrador (POS)',
            'ayuda' => 'Vender en el local y abrir o cerrar la caja.',
        ],
        'domiciliarios' => [
            'etiqueta' => 'Domiciliarios propios',
            'ayuda' => 'Vincular sus propios domiciliarios y recibirles el efectivo.',
        ],
        'inventario' => [
            'etiqueta' => 'Inventario',
            'ayuda' => 'Existencias, conteos, compras, proveedores y traslados.',
        ],
        'creditos' => [
            'etiqueta' => 'Créditos (fiado)',
            'ayuda' => 'Darle cupo a un cliente y recibirle abonos.',
        ],
        'promociones' => [
            'etiqueta' => 'Promociones',
            'ayuda' => 'Descuentos que la tienda pone por su cuenta.',
        ],
    ];

    /** @return list<string> */
    public static function apagados(int $negocioId): array
    {
        return DB::table('business_disabled_modules')
            ->where('business_id', $negocioId)->pluck('module')->map(fn ($m) => (string) $m)->all();
    }

    public static function apagado(int $negocioId, string $modulo): bool
    {
        return in_array($modulo, self::apagados($negocioId), true);
    }

    /** @return list<array{modulo: string, etiqueta: string, ayuda: string, encendido: bool, motivo: ?string}> */
    public static function estado(int $negocioId): array
    {
        $filas = DB::table('business_disabled_modules')->where('business_id', $negocioId)->get()->keyBy('module');

        return array_map(fn (string $m) => [
            'modulo' => $m,
            'etiqueta' => self::MODULOS[$m]['etiqueta'],
            'ayuda' => self::MODULOS[$m]['ayuda'],
            'encendido' => ! $filas->has($m),
            'motivo' => $filas->get($m)?->reason,
        ], array_keys(self::MODULOS));
    }

    /** @param array<string, bool> $encendidos */
    public static function guardar(int $negocioId, array $encendidos, ?string $motivo, ?int $autor): void
    {
        DB::transaction(function () use ($negocioId, $encendidos, $motivo, $autor) {
            foreach ($encendidos as $modulo => $encendido) {
                if (! isset(self::MODULOS[$modulo])) {
                    continue;
                }

                if ($encendido) {
                    DB::table('business_disabled_modules')->where('business_id', $negocioId)->where('module', $modulo)->delete();
                } else {
                    DB::table('business_disabled_modules')->insertOrIgnore([
                        'business_id' => $negocioId, 'module' => $modulo, 'reason' => $motivo, 'disabled_by' => $autor,
                    ]);
                }
            }
        });

    }
}
