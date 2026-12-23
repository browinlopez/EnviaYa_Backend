<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\User;
use Illuminate\Support\Facades\DB;

// Lo que la ficha del panel cuenta de una persona: dónde vive, qué compra y cuándo usó la app.
final class ResumenDelUsuario
{
    /** @return array<string, mixed> */
    public static function de(int $userId): array
    {
        $compradores = DB::table('buyers')->where('user_id', $userId)->pluck('id')->all();

        return [
            'direccion' => self::ultimaDireccion($userId, $compradores),
            'residencia' => self::residencia($userId),
            'compras' => self::compras($compradores),
            'ultimo_uso_app' => DB::table('personal_access_tokens')->where('tokenable_type', User::class)
                ->where('tokenable_id', $userId)->max('last_used_at'),
            'direcciones_guardadas' => DB::table('user_addresses')->where('user_id', $userId)->where('status', 1)->count(),
        ];
    }

    /**
     * @param  list<int>  $compradores
     * @return array<string, mixed>|null
     */
    private static function ultimaDireccion(int $userId, array $compradores): ?array
    {
        // La del último pedido manda: es la foto de cómo se entregó, con torre y apartamento.
        $pedido = $compradores === [] ? null : DB::table('sale_addresses as sa')
            ->join('sales as s', 's.id', '=', 'sa.sale_id')
            ->whereIn('s.buyer_id', $compradores)
            ->orderByDesc('s.id')
            ->first(['sa.address_line', 'sa.municipality_name', 'sa.complex_name', 'sa.tower', 'sa.apartment', 'sa.created_at', 's.id as sale_id']);

        if ($pedido) {
            return [
                'origen' => 'pedido', 'direccion' => $pedido->address_line, 'municipio' => $pedido->municipality_name,
                'conjunto' => $pedido->complex_name, 'torre' => $pedido->tower, 'apartamento' => $pedido->apartment,
                'fecha' => $pedido->created_at, 'pedido_id' => (int) $pedido->sale_id,
            ];
        }

        $guardada = DB::table('user_addresses as a')
            ->leftJoin('municipalities as m', 'm.id', '=', 'a.municipality_id')
            ->leftJoin('residential_complexes as c', 'c.id', '=', 'a.complex_id')
            ->leftJoin('complex_units as un', 'un.id', '=', 'a.complex_unit_id')
            ->leftJoin('complex_towers as t', 't.id', '=', 'un.tower_id')
            ->where('a.user_id', $userId)->where('a.status', 1)
            ->orderByDesc('a.id')
            ->first(['a.address', 'a.street', 'a.name', 'm.name as municipio', 'c.name as conjunto',
                DB::raw('COALESCE(t.name, t.code) as torre'), 'un.unit_code as apartamento']);

        return $guardada ? [
            'origen' => 'registrada', 'direccion' => $guardada->address, 'complemento' => $guardada->street,
            'alias' => $guardada->name, 'municipio' => $guardada->municipio, 'conjunto' => $guardada->conjunto,
            'torre' => $guardada->torre, 'apartamento' => $guardada->apartamento, 'fecha' => null, 'pedido_id' => null,
        ] : null;
    }

    /** @return array<string, mixed>|null */
    private static function residencia(int $userId): ?array
    {
        $fila = DB::table('complex_unit_memberships as cm')
            ->join('complex_units as un', 'un.id', '=', 'cm.complex_unit_id')
            ->join('residential_complexes as c', 'c.id', '=', 'un.complex_id')
            ->leftJoin('complex_towers as t', 't.id', '=', 'un.tower_id')
            ->where('cm.user_id', $userId)->whereNull('cm.ended_at')
            ->orderByDesc('cm.started_at')
            ->first(['c.id as conjunto_id', 'c.name as conjunto', DB::raw('COALESCE(t.name, t.code) as torre'),
                'un.unit_code as apartamento', 'cm.role', 'cm.started_at', 'cm.confirmation_status']);

        return $fila ? [
            'conjunto_id' => (int) $fila->conjunto_id, 'conjunto' => $fila->conjunto, 'torre' => $fila->torre,
            'apartamento' => $fila->apartamento, 'rol' => $fila->role, 'desde' => $fila->started_at,
            'confirmada' => $fila->confirmation_status === 'confirmed',
        ] : null;
    }

    /**
     * @param  list<int>  $compradores
     * @return array<string, mixed>
     */
    private static function compras(array $compradores): array
    {
        $vacio = ['pedidos' => 0, 'cancelados' => 0, 'gastado' => 0.0, 'ultimo' => null, 'tienda_favorita' => null];
        if ($compradores === []) {
            return $vacio;
        }

        $base = fn () => DB::table('sales as s')->whereIn('s.buyer_id', $compradores)->where('s.channel', '<>', 'pos');
        $cifras = $base()->selectRaw("COUNT(*) FILTER (WHERE s.status = 'completed') as pedidos")
            ->selectRaw("COUNT(*) FILTER (WHERE s.status = 'cancelled') as cancelados")
            ->selectRaw("COALESCE(SUM(s.total) FILTER (WHERE s.status = 'completed'), 0) as gastado")->first();

        $ultimo = $base()->join('businesses as b', 'b.id', '=', 's.business_id')->whereNotIn('s.status', ['draft'])
            ->orderByDesc('s.id')->first(['s.id', 's.status', 's.total', 's.created_at', 'b.name as tienda']);

        $favorita = $base()->join('businesses as b', 'b.id', '=', 's.business_id')->where('s.status', 'completed')
            ->groupBy('b.id', 'b.name')->orderByRaw('COUNT(*) DESC')->orderBy('b.name')
            ->first(['b.name', DB::raw('COUNT(*) as pedidos')]);

        return [
            'pedidos' => (int) ($cifras->pedidos ?? 0),
            'cancelados' => (int) ($cifras->cancelados ?? 0),
            'gastado' => round((float) ($cifras->gastado ?? 0), 2),
            'ultimo' => $ultimo ? [
                'id' => (int) $ultimo->id, 'estado' => $ultimo->status, 'total' => round((float) $ultimo->total, 2),
                'fecha' => $ultimo->created_at, 'tienda' => $ultimo->tienda,
            ] : null,
            'tienda_favorita' => $favorita ? ['nombre' => $favorita->name, 'pedidos' => (int) $favorita->pedidos] : null,
        ];
    }
}
