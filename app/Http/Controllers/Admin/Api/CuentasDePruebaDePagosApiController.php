<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AgregarCuentaDePruebaDePagosRequest;
use App\Models\Payment\CuentaDePruebaDePagos;
use App\Services\MediosDePago;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

// La lista de cuentas que ven los medios en «Solo cuentas de prueba».
class CuentasDePruebaDePagosApiController extends Controller
{
    public function index(): JsonResponse
    {
        $filas = DB::table('payment_test_accounts as t')
            ->join('users as u', 'u.id', '=', 't.user_id')
            ->leftJoin('users as a', 'a.id', '=', 't.added_by')
            ->orderByDesc('t.created_at')
            ->get(['t.user_id', 'u.name', 'u.email', 'a.name as agregada_por', 't.created_at']);

        return response()->json(['data' => $filas->map(fn ($f) => [
            'user_id' => (int) $f->user_id,
            'name' => $f->name,
            'email' => $f->email,
            'agregada_por' => $f->agregada_por,
            'created_at' => $f->created_at,
        ])]);
    }

    public function store(AgregarCuentaDePruebaDePagosRequest $request): JsonResponse
    {
        $datos = $request->validated();
        $usuario = DB::table('users')->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($datos['email']))])->first(['id', 'name']);

        if (! $usuario) {
            return response()->json(['message' => 'No hay ninguna cuenta con ese correo.'], 404);
        }

        CuentaDePruebaDePagos::firstOrCreate(['user_id' => $usuario->id], ['added_by' => $request->user()?->getKey()]);
        MediosDePago::olvidar();

        return response()->json(['message' => "{$usuario->name} ya puede probar los medios en prueba.",
            'user_id' => (int) $usuario->id], 201);
    }

    public function destroy(int $userId): JsonResponse
    {
        CuentaDePruebaDePagos::find($userId)?->delete();
        MediosDePago::olvidar();

        return response()->json(['message' => 'La cuenta dejó de ser de prueba.']);
    }
}
