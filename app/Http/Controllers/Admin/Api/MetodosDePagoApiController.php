<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CambiarEstadoDeMetodoDePagoRequest;
use App\Models\Payment\PaymentForms;
use App\Models\Payment\PaymentMethods;
use App\Services\MediosDePago;
use App\Services\PagoEnLinea;
use Illuminate\Http\JsonResponse;

// Expone `se_cobra` porque un medio activo pero no cableado al cobro sale en la app y no cobra.
class MetodosDePagoApiController extends Controller
{
    public function index(): JsonResponse
    {
        $seCobran = PagoEnLinea::metodosQueSeCobran();

        $metodos = PaymentMethods::query()
            ->with(['forms' => fn ($q) => $q->orderBy('payment_forms.id')])
            ->orderBy('id')
            ->get()
            ->map(fn (PaymentMethods $m) => [
                'id' => (int) $m->id,
                'name' => $m->name,
                'code' => $m->code,
                'status' => (int) $m->status,
                'estado' => MediosDePago::estadoDe((int) $m->status, (bool) $m->only_testers),
                'se_cobra' => in_array((int) $m->id, $seCobran, true),
                'forms' => $m->forms->map(fn (PaymentForms $f) => [
                    'id' => (int) $f->id,
                    'name' => $f->name,
                    'status' => (int) $f->status,
                ])->values(),
            ]);

        $formas = PaymentForms::query()
            ->orderBy('id')
            ->get(['id', 'name', 'status'])
            ->map(fn (PaymentForms $f) => [
                'id' => (int) $f->id,
                'name' => $f->name,
                'status' => (int) $f->status,
            ]);

        return response()->json([
            'methods' => $metodos,
            'forms' => $formas,
        ]);
    }

    public function update(CambiarEstadoDeMetodoDePagoRequest $request, int $id): JsonResponse
    {
        $datos = $request->validated();

        $metodo = PaymentMethods::query()->findOrFail($id);
        $estado = $datos['estado'] ?? ((int) $datos['status'] === 1 ? MediosDePago::ENCENDIDO : MediosDePago::APAGADO);
        $metodo->status = $estado === MediosDePago::ENCENDIDO ? 1 : 0;
        $metodo->only_testers = $estado === MediosDePago::PRUEBAS;
        $metodo->save();
        MediosDePago::olvidar();

        return response()->json([
            'estado' => $estado,
            'message' => match ($estado) {
                MediosDePago::ENCENDIDO => "«{$metodo->name}» quedó disponible en la app.",
                MediosDePago::PRUEBAS => "«{$metodo->name}» solo lo verán las cuentas de prueba.",
                default => "«{$metodo->name}» dejó de ofrecerse en la app.",
            },
        ]);
    }

    public function updateForm(CambiarEstadoDeMetodoDePagoRequest $request, int $id): JsonResponse
    {
        $datos = $request->validated();

        $forma = PaymentForms::query()->findOrFail($id);
        $forma->status = (int) $datos['status'];
        $forma->save();

        return response()->json([
            'message' => $forma->status === 1
                ? "«{$forma->name}» quedó activa."
                : "«{$forma->name}» quedó inactiva.",
        ]);
    }
}
