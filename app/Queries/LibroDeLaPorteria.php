<?php

declare(strict_types=1);

namespace App\Queries;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// Las pantallas leen el libro V3 con las columnas de MySQL; los pedidos, de complex_entry_sales.
final class LibroDeLaPorteria
{
    /** Clase de la API → clase de la V3. */
    public const CLASES = [
        'domiciliario' => 'courier',
        'visitante' => 'visitor',
        'servicio' => 'service',
        'domicilio_externo' => 'external_delivery',
    ];

    /** Método de la API → método de la V3. */
    public const METODOS = ['codigo' => 'code', 'cedula' => 'document', 'manual' => 'manual'];

    public static function clase(string $deLaApi): string
    {
        return self::CLASES[$deLaApi] ?? $deLaApi;
    }

    public static function metodo(string $deLaApi): string
    {
        return self::METODOS[$deLaApi] ?? $deLaApi;
    }

    /** `DB::table('complex_entries as e')` de antes. */
    public static function entradas(string $alias = 'e'): Builder
    {
        return DB::query()->fromSub(self::comoAntes(), $alias);
    }

    public static function comoAntes(): Builder
    {
        return DB::table('complex_entries as x')
            ->leftJoin('complex_units as cu', 'cu.id', '=', 'x.complex_unit_id')
            ->leftJoin('complex_towers as ct', 'ct.id', '=', 'cu.tower_id')
            ->select([
                'x.id', 'x.complex_id', 'x.complex_unit_id',
                DB::raw(self::traducir('x.kind', self::CLASES).' as kind'),
                DB::raw(self::traducir('x.method', self::METODOS).' as method'),
                'x.courier_id as domiciliary_id',
                'x.visitor_name', 'x.visitor_document', 'x.visitor_phone', 'x.visitor_company',
                'x.vehicle_plate', 'ct.code as tower', 'cu.unit_code as apartment',
                'x.authorized_by', 'x.notes', 'x.exited_at', 'x.exit_registered_by', 'x.registered_by',
                'x.created_at', 'x.updated_at',
                DB::raw('(SELECT COUNT(*) FROM complex_entry_sales ces WHERE ces.complex_entry_id = x.id) as orders_count'),
                DB::raw(self::PEDIDOS.' as orders'),
            ]);
    }

    // Lo mismo que se congelaba en el JSON: número, puerta y tienda. La puerta es la copia de la venta.
    private const PEDIDOS = "(CASE WHEN x.kind = 'courier' THEN (SELECT COALESCE(json_agg(json_build_object("
        ."'orderSales_id', s.id, 'tower', sa.tower, 'apartment', sa.apartment, 'business_name', b.name,"
        ." 'business_logo', b.logo) ORDER BY s.id), '[]'::json)::text FROM complex_entry_sales ces"
        .' JOIN sales s ON s.id = ces.sale_id LEFT JOIN sale_addresses sa ON sa.sale_id = s.id'
        .' LEFT JOIN businesses b ON b.id = s.business_id WHERE ces.complex_entry_id = x.id) END)';

    /** @param  array<string, string>  $mapa */
    private static function traducir(string $columna, array $mapa): string
    {
        $casos = '';
        foreach ($mapa as $antes => $v3) {
            $casos .= " WHEN '{$v3}' THEN '{$antes}'";
        }

        return "(CASE {$columna}{$casos} ELSE {$columna} END)";
    }
}
