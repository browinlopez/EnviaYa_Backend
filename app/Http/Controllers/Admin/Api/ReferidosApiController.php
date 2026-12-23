<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Services\Ajustes;
use App\Support\RangoDeFechas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReferidosApiController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $buscar = trim((string) $request->query('search', ''));

        $filas = DB::table('referrals as r')
            ->join('users as u', 'u.id', '=', 'r.referrer_user_id')
            ->when($buscar !== '', fn ($w) => $w->where(fn ($x) => $x->where('u.name', 'like', "%{$buscar}%")->orWhere('u.email', 'like', "%{$buscar}%")))
            ->when(RangoDeFechas::opcional($request), fn ($w, $rango) => $w->whereBetween('r.created_at', $rango))
            ->groupBy('r.referrer_user_id', 'u.name', 'u.email')
            ->selectRaw("r.referrer_user_id as user_id, u.name, u.email,
                count(*) as total,
                count(*) filter (where r.status = 1) as qualified,
                count(*) filter (where r.status = 0) as pending,
                (select count(*) from delivery_credits dc where dc.user_id = r.referrer_user_id and dc.reason = 'referido') as rewarded")
            ->orderByDesc('qualified')
            ->orderByDesc('total')
            ->limit(500)
            ->get();

        return response()->json([
            'referidores' => $filas,
            'totals' => [
                'activo' => (bool) Ajustes::valor('operacion.referidos_activo'),
                'referidores' => $filas->count(),
                'calificados' => (int) $filas->sum('qualified'),
                'pendientes' => (int) $filas->sum('pending'),
                'domicilios_dados' => (int) $filas->sum('rewarded'),
            ],
        ]);
    }
}
