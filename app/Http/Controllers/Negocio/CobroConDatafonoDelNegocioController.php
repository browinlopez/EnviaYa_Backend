<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Concerns\RespondeElCobroConDatafono;
use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\CobrarConDatafonoRequest;
use App\Models\Order\OrdersSales;
use App\Services\CobroConDatafono;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Mientras sale la app nueva, la tienda manda el cobro al datáfono del domiciliario desde el panel.
class CobroConDatafonoDelNegocioController extends Controller
{
    use RespondeElCobroConDatafono;

    public function __construct(private readonly CobroConDatafono $datafono) {}

    protected function cobro(): CobroConDatafono
    {
        return $this->datafono;
    }

    public function generar(CobrarConDatafonoRequest $request, int $id): JsonResponse
    {
        $datafono = $request->validated('datafono_id');

        return $this->enviarCobro($this->deLaTienda($request, $id), $datafono === null ? null : (int) $datafono);
    }

    public function estado(Request $request, int $id): JsonResponse
    {
        return $this->verCobro($this->deLaTienda($request, $id));
    }

    public function efectivo(Request $request, int $id): JsonResponse
    {
        return $this->cobrarEnEfectivo($this->deLaTienda($request, $id));
    }

    private function deLaTienda(Request $request, int $id): OrdersSales
    {
        return OrdersSales::where('business_id', (int) $request->attributes->get('busines_id'))->findOrFail($id);
    }
}
