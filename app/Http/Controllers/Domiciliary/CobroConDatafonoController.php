<?php

declare(strict_types=1);

namespace App\Http\Controllers\Domiciliary;

use App\Http\Controllers\Concerns\RespondeElCobroConDatafono;
use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\CobrarConDatafonoRequest;
use App\Models\Order\OrdersSales;
use App\Services\CobroConDatafono;
use App\Services\CobroEnLaPuertaConQr;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// En la puerta: el domiciliario manda el cobro a su datáfono, lo sigue o vuelve a efectivo.
class CobroConDatafonoController extends Controller
{
    use RespondeElCobroConDatafono;

    public function __construct(
        private readonly CobroConDatafono $datafono,
        private readonly CobroEnLaPuertaConQr $puerta,
    ) {}

    protected function cobro(): CobroConDatafono
    {
        return $this->datafono;
    }

    public function generar(CobrarConDatafonoRequest $request, int $id): JsonResponse
    {
        $datafono = $request->validated('datafono_id');

        return $this->enviarCobro($this->suya($request, $id), $datafono === null ? null : (int) $datafono);
    }

    public function estado(Request $request, int $id): JsonResponse
    {
        return $this->verCobro($this->suya($request, $id));
    }

    public function efectivo(Request $request, int $id): JsonResponse
    {
        return $this->cobrarEnEfectivo($this->suya($request, $id));
    }

    private function suya(Request $request, int $id): OrdersSales
    {
        $venta = OrdersSales::findOrFail($id);
        abort_unless($this->puerta->esSuyo($venta, (int) $request->user()->user_id), 404);

        return $venta;
    }
}
